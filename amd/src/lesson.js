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
 * Навигация и локальное состояние разрешённой страницы урока.
 *
 * @module mod_smoothlingua/lesson
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {Dropdown} from 'bootstrap';
import Fragment from 'core/fragment';
import Templates from 'core/templates';
import {get_string as getString} from 'core/str';
import {setUserPreference} from 'core_user/repository';
import * as Media from './material_media';
import * as Ordering from './ordering';

const component = 'mod_smoothlingua';
const variant = '[data-sl-variant]';
const managed = `${variant}[data-sl-mode="managed"]`;
const tab = '[data-sl-tab]';
const tablist = '[data-sl-tablist]';
const panel = '[data-sl-variant-panel]';
const entry = '[data-sl-entry]';
const disclosure = '[data-sl-disclosure]';
const disclosureControls = `${disclosure}, [data-sl-script-toggle]`;
const editable = 'input[type="text"][id], textarea[id], input[type="radio"][id], input[type="checkbox"][id], select[id]';
const initialised = new WeakSet();
const maxPhpInt = '9223372036854775807';

const isId = value => typeof value === 'string' && /^[1-9][0-9]*$/.test(value)
    && (value.length < maxPhpInt.length || (value.length === maxPhpInt.length && value <= maxPhpInt));
const isKey = value => typeof value === 'string' && /^[0-9a-f]{64}$/.test(value);
const compareIds = (left, right) => left.length - right.length || (left < right ? -1 : Number(left > right));
const getOwned = (block, selector) => [...block.querySelectorAll(selector)].filter(element => element.closest(variant) === block);
const isVisible = element => element?.isConnected && !element.closest('[hidden], [inert]') && element.getClientRects().length > 0;
const sameTab = link => (!link.target || link.target.toLowerCase() === '_self') && !link.hasAttribute('download');
const unmodified = event => !event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey;
const controlled = (scope, toggle) => {
    const element = document.getElementById(toggle.getAttribute('aria-controls'));
    return scope.contains(element) ? element : null;
};

/**
 * Разбирает подтверждённые сервером строки ID без преобразования в JS Number.
 *
 * @param {string} json Карта из атрибута шаблона.
 * @param {function(string): boolean} validValue Проверка значений карты.
 * @returns {Map<string, string>}
 */
const readMap = (json, validValue) => {
    const values = JSON.parse(json);
    if (!values || typeof values !== 'object' || Array.isArray(values)) {
        throw new Error('Invalid lesson map');
    }
    const pairs = Object.entries(values);
    if (!pairs.every(([key, value]) => isId(key) && validValue(value))) {
        throw new Error('Invalid lesson map entry');
    }
    return new Map(pairs);
};

const encodeChoices = choices => [...choices].sort(([left], [right]) => compareIds(left, right))
    .map(([block, branch]) => `${block}.${branch}`).join(',');

/**
 * Возвращает URL этого экземпляра Moodle, не принимая параметры другого маршрута.
 *
 * @param {string} href Ссылка из проверяемой разметки.
 * @param {URL} view Базовый URL данного урока.
 * @param {string} cmid ID учебного модуля.
 * @returns {URL|null}
 */
const lessonUrl = (href, view, cmid) => {
    if (!href) {
        return null;
    }
    const url = new URL(href, view);
    const keys = [...url.searchParams.keys()];
    if (url.origin !== view.origin || url.pathname !== view.pathname || url.username || url.password
            || url.searchParams.get('id') !== cmid || keys.length !== new Set(keys).size
            || keys.some(key => !['id', 'page', 'variant'].includes(key))) {
        return null;
    }
    return url;
};

const isCanonical = (url, page, choices) => url && (url.searchParams.get('page') ?? '') === page
    && (url.searchParams.get('variant') ?? '') === encodeChoices(choices);

/**
 * Проверяет маршрут полного чтения, где сервер не выдаёт карту для повторного использования DOM.
 *
 * @param {URL|null} url Адрес полного просмотра.
 * @param {string} page Подтверждённый локатор.
 * @returns {boolean}
 */
const isRefreshUrl = (url, page) => {
    if (!url || (url.searchParams.get('page') ?? '') !== page) {
        return false;
    }
    const raw = url.searchParams.get('variant');
    if (raw === null) {
        return true;
    }
    const choices = new Map();
    for (const pair of raw.split(',')) {
        const [block, branch, extra] = pair.split('.');
        if (extra !== undefined || !isId(block) || !isId(branch) || choices.has(block)) {
            return false;
        }
        choices.set(block, branch);
    }
    return !!page && raw === encodeChoices(choices);
};

const isEditable = field => !field.matches(':disabled, [readonly]') && field.closest('[data-sl-entry="exercise"]')
    && !field.closest('[data-sl-ordering]');

/**
 * Выбирает редактируемые поля упражнения, исключая историю и блоки размещения W.
 *
 * @param {HTMLElement} scope Область урока.
 * @returns {HTMLElement[]}
 */
const fields = scope => [...scope.querySelectorAll(editable)].filter(isEditable);

const fieldValue = (field, initial = false) => {
    if (field.matches('select')) {
        const options = [...field.options];
        const first = !field.multiple && !options.some(option => option.defaultSelected) ? options[0] : null;
        return options.filter(option => initial ? option.defaultSelected || option === first : option.selected)
            .map(option => option.value);
    }
    if (field.matches('[type="radio"], [type="checkbox"]')) {
        return initial ? field.defaultChecked : field.checked;
    }
    return initial ? field.defaultValue : field.value;
};

const restoreField = (field, value) => {
    if (field.matches('select') && Array.isArray(value) && value.every(item => [...field.options].some(o => o.value === item))) {
        [...field.options].forEach(option => {
            option.selected = value.includes(option.value);
        });
    } else if (field.matches('[type="radio"], [type="checkbox"]') && typeof value === 'boolean') {
        field.checked = value;
    } else if (field.matches('textarea, [type="text"]') && typeof value === 'string') {
        field.value = value;
    }
};

/**
 * Возвращает учебные оболочки данного уровня, минуя нейтральные контейнеры Mustache.
 *
 * @param {HTMLElement} container Корень области или группы.
 * @returns {HTMLElement[]}
 */
const entries = container => {
    const result = [];
    const add = element => {
        if (element.matches(entry)) {
            result.push(element);
        } else {
            [...element.children].forEach(add);
        }
    };
    [...container.children].forEach(add);
    return result;
};

/**
 * Фиксирует первый факт и видимый материал в независимой панели варианта.
 *
 * @param {HTMLElement} block Блок вариантов.
 * @param {boolean} hide Активный фильтр.
 * @param {Map<HTMLElement, boolean>} hidden Рассчитанные изменения оболочек.
 * @returns {object}
 */
const variantMaterial = (block, hide, hidden) => {
    const items = getOwned(block, '[data-sl-variant-items]')[0];
    const active = getOwned(block, panel).find(element => element.dataset.slBranch === block.dataset.slSelectedBranch);
    const common = projectScope(items, hide, hidden, items ? [...items.children].filter(element => element.matches(entry)) : []);
    const selected = projectScope(active, hide, hidden);
    const body = getOwned(block, '[data-sl-variant-body]').length > 0
        || !!active && [...active.children].some(child => !child.matches(entry));
    const first = items && [...items.children].map(element => element === active ? selected.first : common.facts.get(element))
        .find(Boolean);
    const awaited = !active && (getOwned(block, tab).length > 0 || block.matches(managed));
    return {
        exercise: common.exercise || selected.exercise,
        material: body || common.material || selected.material,
        visible: body || common.visible || selected.visible,
        first: first ?? (awaited ? 'unselected' : null),
    };
};

/**
 * Готовит обратный проход по авторскому порядку с отдельной проекцией панели.
 *
 * @param {HTMLElement[]} elements Элементы уровня.
 * @param {boolean} hide Активный фильтр.
 * @param {Map<HTMLElement, boolean>} hidden Рассчитанные изменения.
 * @returns {object[]}
 */
const filterTree = (elements, hide, hidden) => elements.map(element => {
    const type = element.dataset.slEntry;
    if (type === 'variants') {
        return {element, type, ...variantMaterial(element, hide, hidden)};
    }
    const children = type === 'group' ? filterTree(entries(element), hide, hidden) : [];
    return {element, type, children, exercise: type === 'exercise' || children.some(child => child.exercise)};
});

/**
 * Сопоставляет теорию ближайшему следующему упражнению в текущей области.
 *
 * @param {object[]} tree Единицы одного уровня.
 * @param {object} scan Текущий факт следующего упражнения.
 * @param {boolean} hide Активный фильтр.
 * @param {Map<HTMLElement, boolean>} hidden Рассчитанные изменения.
 * @returns {object}
 */
const scanFilter = (tree, scan, hide, hidden) => {
    let visible = false;
    let material = false;
    const facts = new Map();
    for (const node of [...tree].reverse()) {
        const {element, type} = node;
        let first = null;
        if (type === 'variants') {
            first = node.first;
            visible ||= node.visible;
            material ||= node.material;
        } else {
            const group = type === 'group' ? scanFilter(node.children, scan, hide, hidden) : null;
            if (group) {
                first = group.first;
            } else if (type === 'exercise') {
                first = element.dataset.slCompleted === 'true' ? 'completed' : 'open';
            }
            const followsHiddenExercise = !!type && ['completed', 'tail'].includes(first ?? scan.next);
            const filtered = hide && (group ? group.material && !group.visible : followsHiddenExercise);
            hidden.set(element, filtered);
            visible ||= !filtered;
            material = true;
        }
        if (first) {
            facts.set(element, first);
            scan.next = first;
        }
    }
    return {visible, material, facts, first: [...facts.values()].pop() ?? null};
};

const projectScope = (container, hide, hidden, elements = container ? entries(container) : []) => {
    const tree = filterTree(elements, hide, hidden);
    const exercise = tree.some(node => node.exercise);
    return {...scanFilter(tree, {next: exercise ? 'tail' : null}, hide, hidden), exercise};
};

/**
 * Разбирает один ответ; до проверки его узлы остаются в инертном шаблоне.
 *
 * @param {string} html Ответ штатного Fragment API.
 * @param {object} request Последнее активное намерение.
 * @param {URL} view Проверенный базовый адрес урока.
 * @returns {object}
 */
const readFragment = (html, request, view) => {
    const template = document.createElement('template');
    template.innerHTML = html;
    const fragment = template.content.firstElementChild;
    if (template.content.childElementCount !== 1 || !fragment.matches('[data-sl-fragment]')
            || [...template.content.childNodes].some(node => node.nodeType === Node.TEXT_NODE && node.textContent.trim())) {
        throw new Error('Invalid lesson fragment');
    }
    const {slOutcome: outcome, slPage: page, slBlock: block, slBranch: branch, slNavKey: navKey,
        slBranchKey: branchKey, slReason: reason} = fragment.dataset;
    const url = lessonUrl(fragment.dataset.slCanonicalUrl, view, request.cmid);
    if (block !== request.block || !['selected', 'denied', 'refresh'].includes(outcome) || page && !isKey(page)
            || (outcome === 'selected' ? branch !== request.branch : !!branch)) {
        throw new Error('Invalid lesson fragment route');
    }
    if (outcome === 'refresh') {
        if (fragment.dataset.slCanonicalUrl && !isRefreshUrl(url, page)) {
            throw new Error('Invalid lesson refresh route');
        }
        return {outcome, url};
    }
    return readReplacement(fragment, request, {outcome, branchKey, navKey, url, page, reason});
};

/**
 * Проверяет метаданные локальной замены отдельно от полного перехода.
 *
 * @param {HTMLElement} fragment Проверенный конверт ответа.
 * @param {object} request Исходное намерение.
 * @param {object} metadata Координаты результата.
 * @returns {object}
 */
const readReplacement = (fragment, request, metadata) => {
    const {outcome, branchKey, navKey, url, page} = metadata;
    const choices = readMap(fragment.dataset.slChoices, isId);
    const keepKeys = readMap(fragment.dataset.slKeepKeys, isKey);
    const target = fragment.querySelector(':scope > [data-sl-fragment-target]');
    if (page !== request.page || !target || !isKey(navKey) || (branchKey && !isKey(branchKey))
            || keepKeys.get(request.block) !== request.keepKey || !isCanonical(url, page, choices)
            || (outcome === 'selected' ? choices.get(request.block) !== request.branch : choices.has(request.block))) {
        throw new Error('Invalid lesson fragment scope');
    }
    fragment.querySelectorAll('script').forEach(script => script.remove());
    return {...metadata, choices, keepKeys, target,
        select: fragment.querySelector(':scope > [data-sl-fragment-select]'),
        navigation: fragment.querySelector(':scope > [data-sl-fragment-nav]')};
};

/** Координирует делегированные обработчики и состояние одного открытого документа. */
class Lesson {
    /**
     * @param {HTMLElement} root Корень принятой серверной страницы.
     * @param {URL} view Базовый URL данного урока.
     */
    constructor(root, view) {
        this.root = root;
        this.view = view;
        this.cmid = root.dataset.slCmid;
        this.page = root.dataset.slLocator;
        this.choices = readMap(root.dataset.slChoices, isId);
        this.navKey = root.dataset.slNavKey;
        this.protected = root.querySelector('[data-sl-protected]');
        this.scope = this.protected.querySelector(':scope > [data-sl-scope]');
        this.exit = root.querySelector('[data-sl-exit]');
        this.status = root.querySelector('[data-sl-status]');
        this.heading = document.getElementById(`smoothlingua-page-title-${this.cmid}`);
        this.title = document.getElementById(`smoothlingua-lesson-title-${this.cmid}`)?.closest('h2');
        this.navSelector = `[data-sl-nav="${this.cmid}"][data-sl-cmid="${this.cmid}"]`;
        this.goId = `smoothlingua-page-go-${this.cmid}`;
        this.selectId = `smoothlingua-page-select-${this.cmid}`;
        this.canonical = lessonUrl(root.dataset.slCanonicalUrl, view, this.cmid) ?? view;
        this.pendingBlocks = new Map();
        this.memory = new Map();
        this.preferences = new Map();
        this.intent = 0;
        this.statusVersion = 0;
        this.exited = false;
        this.suspended = false;
    }

    /** Привязывает обработчики один раз, включая внешнее оглавление Moodle. */
    bind() {
        this.root.querySelectorAll('[data-sl-preference]').forEach(control => {
            this.preferences.set(control, {saved: control.checked, wanted: control.checked, writing: false, failed: false});
        });
        const announce = message => this.announce(message);
        Media.bind(this.root, announce);
        Ordering.bind(this.root, announce);
        this.promoteTabs(this.root);
        this.root.addEventListener('focusin', event => this.focusTab(event));
        this.root.addEventListener('keydown', event => this.keydown(event));
        this.root.addEventListener('pointerdown', event => {
            this.pointerTab = event.target.closest(tab);
        });
        window.addEventListener('pointerup', () => setTimeout(() => {
            this.pointerTab = null;
        }, 0));
        window.addEventListener('pointercancel', () => {
            this.pointerTab = null;
        });
        this.root.addEventListener('change', event => this.change(event));
        document.addEventListener('click', event => this.click(event));
        this.root.addEventListener('submit', event => this.submit(event));
        window.addEventListener('pagehide', () => this.pagehide());
        window.addEventListener('pageshow', event => {
            if (event.persisted && this.suspended) {
                this.visit(this.canonical);
            }
        });
    }

    /** Проверяет, что виджету всё ещё принадлежит живой корень. */
    live() {
        return !this.suspended && this.root.isConnected && document.getElementById(this.root.id) === this.root;
    }

    /** @param {string} message Готовое локализованное сообщение. */
    announce(message) {
        if (this.quiet || !this.live() || !message) {
            return;
        }
        const version = ++this.statusVersion;
        this.writeStatus(version, message);
    }

    /**
     * Получает строку Moodle, оставляя право объявления последнему действию.
     *
     * @param {string} key Ключ локализации.
     * @param {string} label Название элемента.
     * @param {boolean} paused Была фактическая автопауза.
     */
    say(key, label, paused = false) {
        this.announceWithPause(getString(key, component, label), paused);
    }

    /**
     * @param {string|Promise<string>} message Сообщение о действии.
     * @param {boolean} paused Была фактическая автопауза.
     */
    announceWithPause(message, paused) {
        if (!this.live()) {
            return;
        }
        const version = ++this.statusVersion;
        const playback = paused ? getString('playerplaybackpaused', component) : '';
        Promise.all([message, playback])
            .then(parts => this.writeStatus(version, parts.filter(Boolean).join(' ')))
            .catch(() => this.writeStatus(version, ''));
    }

    /**
     * Сохраняет постоянную live-область и отделяет повтор объявления по времени.
     *
     * @param {number} version Номер объявления.
     * @param {string} message Сообщение после действия.
     */
    writeStatus(version, message) {
        if (!this.live() || version !== this.statusVersion) {
            return;
        }
        if (this.status.textContent !== message) {
            this.status.textContent = message;
            return;
        }
        this.status.textContent = '';
        requestAnimationFrame(() => requestAnimationFrame(() => {
            if (this.live() && version === this.statusVersion) {
                this.status.textContent = message;
            }
        }));
    }

    /** @param {HTMLElement|null} element Точка продолжения клавиатурного обхода. */
    focus(element) {
        if (isVisible(element)) {
            this.movingFocus = true;
            element.focus();
            this.movingFocus = false;
        }
    }

    /**
     * Закрывает открытые меню и останавливает воспроизведение перед скрытием диапазона.
     *
     * @param {HTMLElement} scope Скрываемая или удаляемая область.
     * @returns {boolean}
     */
    pause(scope) {
        this.quiet = true;
        try {
            scope.querySelectorAll('[data-sl-material-menu] [data-bs-toggle="dropdown"][aria-expanded="true"]')
                .forEach(toggle => Dropdown.getInstance(toggle)?.hide());
            return Media.pause(scope);
        } finally {
            this.quiet = false;
        }
    }

    /**
     * Управляет собственным раскрытием карточки и логичной точкой фокуса.
     *
     * @param {HTMLButtonElement} toggle Кнопка раскрытия.
     * @param {boolean} open Требуемое состояние.
     */
    setDisclosure(toggle, open) {
        const content = controlled(this.root, toggle);
        if (!content) {
            return;
        }
        const paused = !open && this.pause(content);
        this.focus(toggle);
        content.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        this.say(open ? 'playeropened' : 'playerclosed', toggle.textContent.trim(), paused);
    }

    /**
     * Сначала возвращает фокус, потом скрывает только изменившиеся видимые диапазоны.
     *
     * @param {HTMLElement|null} filter Переключатель, запустивший фильтр.
     * @returns {boolean}
     */
    refreshFilter(filter = null) {
        const hidden = new Map();
        const view = projectScope(this.scope, this.root.dataset.slHideCompleted === 'true', hidden);
        const closing = [...hidden].filter(([element, hide]) => hide && !element.hidden).map(([element]) => element);
        const visibleClosing = closing.filter(element => isVisible(element)
            && !closing.some(ancestor => ancestor !== element && ancestor.contains(element)));
        let paused = false;
        for (const element of visibleClosing) {
            paused = this.pause(element) || paused;
        }
        const active = document.activeElement;
        const hiddenFocus = closing.find(element => element.contains(active));
        if (hiddenFocus) {
            this.focus(filter ?? this.filterFocus(hiddenFocus, closing));
        }
        hidden.forEach((hide, element) => {
            element.hidden = hide;
        });
        this.root.querySelector('[data-sl-filter-empty]').hidden = !view.material || view.visible;
        return paused;
    }

    /**
     * @param {HTMLElement} hidden Карточка с прежним фокусом.
     * @param {HTMLElement[]} closing Скрываемые элементы.
     * @returns {HTMLElement} Соседний заголовок либо заголовок страницы.
     */
    filterFocus(hidden, closing) {
        const headings = 'h4[data-sl-title], h5[data-sl-title], h6[data-sl-title]';
        const candidates = [...this.scope.querySelectorAll(`${disclosure}, ${headings}`)]
            .filter(element => isVisible(element) && !closing.some(ancestor => ancestor.contains(element)));
        return candidates.find(element => hidden.compareDocumentPosition(element) === Node.DOCUMENT_POSITION_FOLLOWING)
            ?? candidates.pop() ?? this.heading;
    }

    /** @param {HTMLElement} scope Первичный DOM или изменённый диапазон. */
    promoteTabs(scope) {
        const blocks = scope.matches(managed) ? [scope, ...scope.querySelectorAll(managed)] : [...scope.querySelectorAll(managed)];
        for (const block of blocks) {
            getOwned(block, tablist).forEach(list => list.setAttribute('role', 'tablist'));
            getOwned(block, tab).forEach(link => {
                link.setAttribute('role', 'tab');
                link.setAttribute('aria-selected', link.dataset.slSelected);
                link.tabIndex = Number(link.dataset.slTabindex);
                link.parentElement.setAttribute('role', 'presentation');
                link.removeAttribute('aria-current');
            });
            getOwned(block, panel).forEach(element => {
                element.setAttribute('role', 'tabpanel');
                element.tabIndex = 0;
            });
        }
    }

    /** @param {FocusEvent} event Фокус внутри урока. */
    focusTab(event) {
        const link = event.target.closest(tab);
        if (link && !this.movingFocus && link !== this.pointerTab && link.getAttribute('aria-selected') !== 'true'
                && !this.exited && this.live()) {
            this.selectVariant(link);
        }
    }

    /** @param {KeyboardEvent} event Клавиша в уроке. */
    keydown(event) {
        this.pointerTab = null;
        const link = event.target.closest(tab);
        if (!link || event.defaultPrevented || !unmodified(event) || this.exited || !this.live()) {
            return;
        }
        if (link.matches('a') && ['Enter', ' '].includes(event.key)) {
            event.stopPropagation();
            event.preventDefault();
            if (!event.repeat) {
                this.selectVariant(link);
            }
        } else if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
            event.stopPropagation();
            event.preventDefault();
            this.moveTab(link, event.key);
        }
    }

    /**
     * @param {HTMLElement} link Исходная вкладка.
     * @param {string} key Клавиша перемещения.
     */
    moveTab(link, key) {
        const list = link.closest(tablist);
        const links = [...list.querySelectorAll(tab)].filter(item => item.closest(tablist) === list && isVisible(item));
        const index = links.indexOf(link);
        const rtl = window.right_to_left?.() ?? false;
        const direction = (key === 'ArrowRight') !== rtl ? 1 : -1;
        const edge = key === 'Home' ? links[0] : links.at(-1);
        const relative = links[(index + direction + links.length) % links.length];
        const next = key === 'Home' || key === 'End' ? edge : relative;
        if (next && next !== link) {
            this.focus(next);
            if (next.getAttribute('aria-selected') !== 'true' || (this.request?.link !== next && this.pendingBlocks.size)) {
                this.selectVariant(next);
            }
        }
    }

    /** @param {HTMLElement} link Вкладка в действующем селекторе. */
    selectVariant(link) {
        const block = link.closest(variant);
        if (!block || !isVisible(link) || !controlled(block, link)) {
            return;
        }
        if (block.matches(managed)) {
            this.selectManaged(block, link);
            return;
        }
        if (link.getAttribute('aria-selected') === 'true') {
            return;
        }
        const previous = getOwned(block, `${tab}[aria-selected="true"]`)[0];
        const previousPanel = previous && controlled(block, previous);
        const paused = !!previousPanel && this.pause(previousPanel);
        this.focus(link);
        block.dataset.slSelectedBranch = link.dataset.slBranch;
        getOwned(block, tab).forEach(item => {
            const selected = item === link;
            item.setAttribute('aria-selected', String(selected));
            item.tabIndex = selected ? 0 : -1;
            item.classList.toggle('active', selected);
            controlled(block, item).hidden = !selected;
        });
        this.say('playerselected', link.textContent.trim(), this.refreshFilter() || paused);
    }

    /** @param {MouseEvent} event Активация в уроке или его боковом оглавлении. */
    click(event) {
        if (event.defaultPrevented || event.button !== 0 || !unmodified(event) || !this.live()) {
            return;
        }
        if (this.root.contains(event.target) && !this.exited) {
            const toggle = event.target.closest(disclosure);
            if (toggle) {
                this.setDisclosure(toggle, toggle.getAttribute('aria-expanded') !== 'true');
                return;
            }
            const link = event.target.closest(tab);
            if (link && (!link.matches('a') || sameTab(link))) {
                event.preventDefault();
                this.pointerTab = null;
                this.selectVariant(link);
                return;
            }
            if (event.target.closest('[data-sl-preference-retry]')) {
                this.preferences.forEach((state, control) => {
                    if (state.failed) {
                        this.savePreference(control, state);
                    }
                });
                return;
            }
        }
        const link = event.target.closest('a[href]');
        if (link && sameTab(link) && (this.root.contains(link) || link.closest(this.navSelector))
                && lessonUrl(link.href, this.view, this.cmid) && this.preferencesPending()) {
            event.preventDefault();
            const url = link.href;
            this.deferNavigation(() => window.location.assign(url));
        }
    }

    /** @param {Event} event Изменение поля или настройки представления. */
    change(event) {
        const field = event.target;
        const preference = this.preferences.get(field);
        if (preference) {
            preference.wanted = field.checked;
            if (field.dataset.slPreference === 'hidecompleted') {
                this.root.dataset.slHideCompleted = String(field.checked);
                if (this.refreshFilter(field)) {
                    this.say('playerplaybackpaused');
                }
            } else {
                this.root.dataset.slAutoExpand = String(field.checked);
            }
            if (this.root.dataset.slCanPersistPreferences === 'true') {
                this.savePreference(field, preference);
            }
        } else if (field.matches(editable) && isEditable(field)) {
            this.say('playeranswerchanged');
        }
    }

    /** @returns {boolean} Идёт запись хотя бы одной настройки. */
    preferencesPending() {
        return [...this.preferences.values()].some(state => state.writing);
    }

    /**
     * Записывает одно значение и затем обрабатывает последнее поступившее изменение.
     *
     * @param {HTMLInputElement} control Переключатель настройки.
     * @param {object} state Локальное состояние её очереди.
     */
    async savePreference(control, state) {
        if (state.writing || !state.failed && state.saved === state.wanted) {
            return;
        }
        state.writing = true;
        const wanted = state.wanted;
        const value = wanted ? '1' : '0';
        const key = `smoothlingua_${control.dataset.slPreference}`;
        try {
            const saved = await setUserPreference(key, value);
            state.failed = !Object.hasOwn(saved, key) || ![value, Number(value), wanted].includes(saved[key]);
        } catch {
            state.failed = true;
        }
        if (!state.failed) {
            state.saved = wanted;
        }
        state.writing = false;
        if (state.wanted !== wanted) {
            this.savePreference(control, state);
        }
        this.preferenceFeedback();
        this.finishNavigation();
    }

    /** Отображает состояние записи и возвращает фокус с исчезающего повтора. */
    preferenceFeedback() {
        if (!this.live() || this.exited) {
            return;
        }
        const alert = this.root.querySelector('[data-sl-preference-error]');
        const failed = [...this.preferences].find(([, state]) => state.failed);
        if (!failed && alert.contains(document.activeElement)) {
            this.focus(this.preferences.keys().next().value);
        }
        const announce = alert.hidden && failed;
        alert.hidden = !failed;
        if (announce) {
            this.announce(alert.querySelector('p').textContent.trim());
        }
    }

    /** @param {SubmitEvent} event Штатная отправка url_select. */
    submit(event) {
        if (event.defaultPrevented || event.target.id !== this.goId || !this.preferencesPending() || this.resubmitting) {
            return;
        }
        const form = event.target;
        const submitter = event.submitter;
        event.preventDefault();
        this.deferNavigation(() => {
            this.resubmitting = true;
            try {
                form.requestSubmit(submitter ?? undefined);
            } finally {
                this.resubmitting = false;
            }
        });
    }

    /** @param {function(): void} navigate Последнее намерение обычного перехода. */
    deferNavigation(navigate) {
        this.navigation = navigate;
        ++this.intent;
        this.finishNavigation();
    }

    /** Выпускает последнее намерение после обработки обеих очередей. */
    finishNavigation() {
        if (this.navigation && !this.preferencesPending() && this.live()) {
            const navigate = this.navigation;
            this.navigation = null;
            navigate();
        }
    }

    /**
     * Готовит маршрут подтверждённых непересекающихся и родительских пар.
     *
     * @param {HTMLElement} block Целевой блок.
     * @param {HTMLElement} link Выбранная вкладка.
     * @returns {Map<string, string>}
     */
    targetChoices(block, link) {
        const choices = new Map(this.choices);
        block.querySelectorAll(managed).forEach(nested => choices.delete(nested.dataset.slBlock));
        choices.set(block.dataset.slBlock, link.dataset.slBranch);
        return choices;
    }

    /**
     * Скрывает прежнюю панель цели и запускает новое чтение.
     *
     * @param {HTMLElement} block Целевой блок.
     * @param {HTMLAnchorElement} link Запрошенная вкладка.
     */
    selectManaged(block, link) {
        if (this.request?.link === link && this.request.intent === this.intent) {
            return;
        }
        const {slBlock: blockId, slKeepKey: keepKey} = block.dataset;
        const branch = link.dataset.slBranch;
        if (![blockId, branch].every(isId) || ![keepKey, this.navKey, this.page].every(isKey)) {
            this.failRead();
            return;
        }
        this.navigation = null;
        const request = {intent: ++this.intent, cmid: this.cmid, page: this.page, block: blockId,
            branch, keepKey, blockElement: block, link};
        this.request = request;
        this.focus(link);
        this.waiting(block);
        this.say('playervariantloading');
        Fragment.loadFragment(component, 'managed_variant', this.root.dataset.slContextid, {
            page: request.page, variant: encodeChoices(this.targetChoices(block, link)), block: blockId,
            branch, keepkey: keepKey, navkey: this.navKey,
        }).done((html, fragmentJavascript) => this.receive(request, html, fragmentJavascript)).fail(() => {
            if (this.accepts(request)) {
                this.failRead();
            }
        });
    }

    /** @param {HTMLElement} block Блок с запрошенной перепроверкой. */
    waiting(block) {
        if (this.pendingBlocks.has(block)) {
            return;
        }
        const previous = getOwned(block, panel).find(element => element.dataset.slBranch === block.dataset.slSelectedBranch);
        const paused = !!previous && this.pause(previous);
        if (previous) {
            previous.hidden = true;
        }
        block.setAttribute('aria-busy', 'true');
        this.pendingBlocks.set(block, {previous, paused});
    }

    /**
     * @param {object} request Проверяемое намерение.
     * @returns {boolean}
     */
    accepts(request) {
        return this.live() && !this.exited && this.intent === request.intent && this.request === request
            && request.cmid === this.root.dataset.slCmid && request.page === this.root.dataset.slLocator
            && this.root.contains(request.blockElement) && request.blockElement.dataset.slBlock === request.block
            && request.blockElement.contains(request.link) && request.link.dataset.slBranch === request.branch;
    }

    /**
     * Применяет один ответ после проверки запроса и его конверта.
     *
     * @param {object} request Связанное намерение.
     * @param {string} html Разметка Fragment API.
     * @param {string} fragmentJavascript Служебные требования Core, уже исполненные исходным GET.
     */
    receive(request, html, fragmentJavascript) {
        if (!this.accepts(request)) {
            return;
        }
        try {
            if (typeof fragmentJavascript !== 'string') {
                throw new Error('Invalid lesson fragment requirements');
            }
            const response = readFragment(html, request, this.view);
            if (response.outcome === 'refresh') {
                this.failRead(response.url);
            } else {
                this.replaceVariant(request, response);
            }
        } catch {
            this.failRead();
        }
    }

    /**
     * Сверяет навигационные слоты до каких-либо изменений DOM.
     *
     * @param {object} response Принятый ответ с двумя областями навигации.
     * @returns {object|null}
     */
    newNavigation(response) {
        if (response.navKey === this.navKey) {
            return null;
        }
        const select = this.protected.querySelector(':scope > [data-sl-page-select]');
        const oldNav = document.querySelector(this.navSelector);
        const newNav = response.navigation?.querySelector(this.navSelector);
        if (!select || !response.select || !newNav) {
            throw new Error('Invalid lesson navigation');
        }
        return {select, oldNav, newNav, contents: response.select};
    }

    /**
     * Сопоставляет фокус заменяемой навигации по прежней логической ссылке или действию.
     *
     * @param {object} navigation Две подготовленные области навигации.
     * @returns {HTMLElement|null}
     */
    replaceNavigation(navigation) {
        const {select, contents, oldNav, newNav} = navigation;
        const active = document.activeElement;
        const selectFocused = select.contains(active);
        const navFocused = oldNav?.contains(active);
        select.replaceChildren(...contents.childNodes);
        oldNav?.replaceWith(newNav);
        if (selectFocused) {
            return document.getElementById(active.id) ?? (active.type === 'submit'
                ? document.getElementById(this.goId)?.querySelector('[type="submit"]') : this.heading);
        }
        if (navFocused) {
            const previous = active.closest('a[href]');
            const previousPage = lessonUrl(previous?.href, this.view, this.cmid)?.searchParams.get('page');
            return [...newNav.querySelectorAll('a[href]')].find(link => link.href === previous?.href || (previousPage
                && lessonUrl(link.href, this.view, this.cmid)?.searchParams.get('page') === previousPage)) ?? this.heading;
        }
        return null;
    }

    /**
     * Заменяет разрешённый диапазон через один штатный lifecycle Moodle.
     *
     * @param {object} request Активное намерение.
     * @param {object} response Проверенные метаданные и разметка.
     */
    replaceVariant(request, response) {
        const block = request.blockElement;
        const scope = getOwned(block, '[data-sl-variant-content]')[0];
        const navigation = this.newNavigation(response);
        const oldFocus = scope.contains(document.activeElement);
        const {paused} = this.pendingBlocks.get(block);
        const selected = response.outcome === 'selected';
        this.checkVariant(scope, request, response);
        this.remember(block, request, response);
        if (oldFocus) {
            this.focus(this.heading);
        }
        const replacementPaused = this.pause(scope);
        Media.dispose(scope);
        Templates.replaceNodeContents(scope, response.target.innerHTML, '');
        block.dataset.slSelectedBranch = selected ? request.branch : '';
        block.dataset.slBranchKey = response.branchKey ?? '';
        this.promoteTabs(block);
        this.restoreBranch(block, request.branch);
        this.confirmReplacement(block, response);
        const navFocus = navigation ? this.replaceNavigation(navigation) : null;
        this.updateLinks();
        const filterPaused = this.refreshFilter();
        const newLink = selected && getOwned(block, tab).find(link => link.dataset.slBranch === request.branch);
        if (oldFocus || navFocus) {
            this.focus(navFocus ?? (newLink || this.blockFocus(block)));
        }
        window.history.replaceState(null, '', response.url.href);
        this.reportVariant(response, request, paused || replacementPaused || filterPaused, newLink);
    }

    /**
     * Проверяет штатные цели ARIA и все сохраняемые управляемые области.
     *
     * @param {HTMLElement} scope Заменяемая область.
     * @param {object} request Намерение.
     * @param {object} response Проверяемая выдача.
     */
    checkVariant(scope, request, response) {
        if ([...this.root.querySelectorAll(managed)].some(block => !scope.contains(block)
            && !response.keepKeys.has(block.dataset.slBlock))) {
            throw new Error('Unconfirmed lesson scope');
        }
        const panels = [...response.target.querySelectorAll(panel)].filter(element => !element.closest(variant));
        if (response.outcome === 'selected') {
            const id = `${request.blockElement.id}-tab-${request.branch}`;
            const selected = response.target.querySelector(`#${id}[data-sl-selected="true"]`);
            if (!selected || !panels.some(element => element.id === selected.getAttribute('aria-controls') && !element.hidden)
                    || response.url.hash !== `#${id}`) {
                throw new Error('Invalid selected lesson panel');
            }
        } else if (panels.some(element => !element.hidden || element.children.length || element.textContent.trim())) {
            throw new Error('Invalid denied lesson panel');
        }
    }

    /**
     * @param {HTMLElement} block Блок вариантов.
     * @returns {HTMLElement} Доступная точка входа блока или страницы.
     */
    blockFocus(block) {
        return getOwned(block, `${tab}[tabindex="0"], [data-sl-title]`).find(isVisible) ?? this.heading;
    }

    /**
     * @param {object} response Результат чтения.
     * @param {object} request Намерение выбора.
     * @param {boolean} paused Была фактическая автопауза.
     * @param {HTMLElement|false|undefined} link Вновь принятая вкладка.
     */
    reportVariant(response, request, paused, link) {
        if (link) {
            this.say('playerselected', link.textContent.trim(), paused);
        } else if (response.reason) {
            this.announceWithPause(response.reason, paused);
        } else {
            this.say('lessonvariantunavailable', undefined, paused);
        }
        if (this.request === request) {
            this.request = null;
        }
    }

    /**
     * Запоминает только локальные поля, раскрытия и размещения доказанной прежней панели.
     *
     * @param {HTMLElement} block Целевой блок.
     * @param {object} request Намерение выбора.
     * @param {object} response Новый допуск цели.
     */
    remember(block, request, response) {
        const {previous} = this.pendingBlocks.get(block);
        const ownTabs = [...response.target.querySelectorAll(tab)].filter(link => !link.closest(variant));
        const allowed = new Set(ownTabs.map(link => link.getAttribute('aria-controls')));
        const allowedPrevious = response.outcome === 'selected' && previous && allowed.has(previous.id);
        if (allowedPrevious && isKey(block.dataset.slBranchKey)) {
            this.captureBranch(block, previous);
        }
        if (response.outcome === 'denied') {
            allowed.delete(previous?.id);
            allowed.delete(`${block.id}-panel-${request.branch}`);
        }
        for (const [id, record] of this.memory) {
            const branch = record.path.find(item => item.startsWith(`${block.id}-panel-`));
            if (branch && !allowed.has(branch)) {
                this.memory.delete(id);
            }
        }
    }

    /**
     * @param {HTMLElement} block Блок с прежним подтверждённым ключом.
     * @param {HTMLElement} previous Прежняя ветвь этого блока.
     */
    captureBranch(block, previous) {
        const values = new Map();
        for (const field of fields(previous)) {
            const value = fieldValue(field);
            if (JSON.stringify(value) !== JSON.stringify(fieldValue(field, true))) {
                values.set(field.id, value);
            }
        }
        const disclosures = new Map([...previous.querySelectorAll(disclosureControls)].map(toggle => [
            toggle.getAttribute('aria-controls'), toggle.getAttribute('aria-expanded') === 'true',
        ]));
        const path = [];
        for (let element = previous; element; element = element.parentElement.closest(panel)) {
            path.push(element.id);
        }
        this.memory.set(previous.id, {path, key: block.dataset.slBranchKey, values, disclosures,
            ordering: Ordering.capture(previous)});
    }

    /**
     * @param {HTMLElement} block Блок с новым подтверждённым ключом выбранной ветви.
     * @param {string} branch Запрошенная ветвь.
     */
    restoreBranch(block, branch) {
        const id = `${block.id}-panel-${branch}`;
        const previous = this.memory.get(id);
        if (!previous) {
            return;
        }
        this.memory.delete(id);
        if (block.dataset.slSelectedBranch !== branch || block.dataset.slBranchKey !== previous.key) {
            return;
        }
        const scope = getOwned(block, panel).find(element => element.id === id);
        for (const field of fields(scope)) {
            if (previous.values.has(field.id)) {
                restoreField(field, previous.values.get(field.id));
            }
        }
        scope.querySelectorAll(disclosureControls).forEach(toggle => {
            const content = controlled(scope, toggle);
            if (content && previous.disclosures.has(content.id)) {
                const open = previous.disclosures.get(content.id);
                toggle.setAttribute('aria-expanded', String(open));
                content.hidden = !open;
            }
        });
        Ordering.restore(scope, previous.ordering);
    }

    /**
     * Обновляет ключи и возвращает панели соседей, подтверждённые общим ключом ответа.
     *
     * @param {HTMLElement} block Заменённый блок.
     * @param {object} response Новые ключи и канонический маршрут.
     */
    confirmReplacement(block, response) {
        for (let ancestor = block.parentElement.closest(managed); ancestor; ancestor = ancestor.parentElement.closest(managed)) {
            // Новый ключ ветви получен только для цели. Внешняя ветвь теперь содержит другую проекцию.
            ancestor.dataset.slBranchKey = '';
            const selected = ancestor.dataset.slSelectedBranch;
            this.memory.delete(`${ancestor.id}-panel-${selected}`);
        }
        this.root.querySelectorAll(managed).forEach(element => {
            element.dataset.slKeepKey = response.keepKeys.get(element.dataset.slBlock) ?? '';
        });
        for (const [pending, {previous}] of this.pendingBlocks) {
            if (this.root.contains(pending)) {
                pending.removeAttribute('aria-busy');
                if (pending !== block && previous && response.choices.get(pending.dataset.slBlock) === previous.dataset.slBranch) {
                    previous.hidden = false;
                }
            }
        }
        this.pendingBlocks.clear();
        this.choices = response.choices;
        this.navKey = response.navKey;
        this.root.dataset.slChoices = JSON.stringify(Object.fromEntries(response.choices));
        this.root.dataset.slNavKey = response.navKey;
        this.canonical = response.url;
        this.root.dataset.slCanonicalUrl = response.url.href;
    }

    /**
     * @param {Map<string, string>} choices Проверенный набор вариантов.
     * @param {string} hash Стабильный фокусируемый якорь вкладки.
     * @returns {string}
     */
    route(choices, hash = '') {
        const url = new URL(this.view.href);
        url.searchParams.set('page', this.page);
        if (choices.size) {
            url.searchParams.set('variant', encodeChoices(choices));
        }
        url.hash = hash;
        return url.href;
    }

    /** Синхронизирует действующие GET ссылки, не затрагивая выбор Go пользователя. */
    updateLinks() {
        this.root.querySelectorAll(managed).forEach(block => {
            getOwned(block, tab).forEach(link => {
                link.href = this.route(this.targetChoices(block, link), link.id);
            });
        });
        const current = this.route(this.choices);
        const sidebar = document.querySelector(`${this.navSelector} a[aria-current="page"]`);
        const option = document.getElementById(this.selectId)?.querySelector('option[selected]');
        if (sidebar) {
            sidebar.href = current;
        }
        if (option) {
            option.value = current;
        }
    }

    /** @param {URL|null} url Если есть, подтверждённый сервером переход на новый GET. */
    failRead(url = null) {
        if (this.exited) {
            return;
        }
        this.exit.hidden = false;
        this.focus(this.exit);
        this.protect();
        this.exited = true;
        Media.dispose(this.protected);
        this.protected.remove();
        this.title?.remove();
        document.querySelector(this.navSelector)?.remove();
        this.canonical = url ?? this.view;
        if (url) {
            this.deferNavigation(() => this.visit(url));
        } else {
            window.history.replaceState(null, '', this.view.href);
            this.say('playervariantreadfailed');
        }
    }

    /** Синхронно убирает защищённый материал из вида и инвалидирует ожидающие чтения. */
    protect() {
        ++this.intent;
        ++this.statusVersion;
        this.memory.clear();
        this.pendingBlocks.clear();
        this.request = null;
        this.navigation = null;
        this.pause(this.protected);
        this.protected.hidden = true;
        this.protected.inert = true;
        if (this.title) {
            this.title.hidden = true;
        }
        const nav = document.querySelector(this.navSelector);
        if (nav) {
            nav.hidden = true;
            nav.inert = true;
        }
        this.status.textContent = '';
    }

    /** Защищает документ, даже если браузер сохраняет его как bfcache entry. */
    pagehide() {
        if (!this.exited) {
            this.protect();
        }
        this.suspended = true;
    }

    /** @param {URL} url Маршрут повторного GET. */
    visit(url) {
        const current = new URL(window.location.href);
        if (current.origin === url.origin && current.pathname === url.pathname && current.search === url.search) {
            window.location.reload();
        } else {
            window.location.replace(url.href);
        }
    }
}

/**
 * Подключает управление к одному серверному уроку.
 *
 * @param {string} rootId ID из Mustache и Moodle page requirements.
 */
export const init = rootId => {
    const root = document.getElementById(rootId);
    if (!root?.matches('[data-sl-lesson]') || initialised.has(root) || !isId(root.dataset.slCmid)) {
        return;
    }
    const view = new URL(root.dataset.slViewUrl, window.location.href);
    if (view.origin !== window.location.origin || !lessonUrl(view.href, view, root.dataset.slCmid)) {
        return;
    }
    const lesson = new Lesson(root, view);
    lesson.bind();
    initialised.add(root);
};
