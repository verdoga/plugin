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
import {notifyFilterContentUpdated} from 'core_filters/events';
import {get_string as getString} from 'core/str';
import Ajax from 'core/ajax';
import * as AnswerEditor from './answer_editor';
import * as Media from './material_media';
import * as Ordering from './ordering';

const component = 'mod_smoothlingua';
const preferenceFlags = ['hidecompleted', 'autoexpand', 'expandmedia', 'subtitles'];
const variant = '[data-sl-variant]';
const managed = `${variant}[data-sl-mode="managed"]`;
const tab = '[data-sl-tab]';
const assignmentLink = 'a[data-sl-assignment-link]';
const keyboardSwapKey = 'mod_smoothlingua/keyboard-swap';
const tablist = '[data-sl-tablist]';
const panel = '[data-sl-variant-panel]';
const entry = '[data-sl-entry]';
const disclosure = '[data-sl-disclosure]';
const disclosureControls = `${disclosure}, [data-sl-script-toggle]`;
const editable = 'input[type="text"][id], textarea[id], input[type="radio"][id], input[type="checkbox"][id], select[id]';
const textField = '[data-sl-field]:is(input[type="text"], textarea)';
const workOwner = '[data-sl-work-owner]';
const workStep = '[data-sl-work-step]';
const widget = '[data-sl-widget][data-sl-node-source]';
const answerKey = '[data-sl-answer-key]';
const workAction = 'button[data-sl-work-action]';
const answerEditor = 'textarea[data-sl-answer-editor]';
const fieldAddress = field => field.dataset.slLogicalFieldId ?? field.id;
const workOperations = ['check', 'submit', 'nextstep', 'redostep', 'redo'];
const stepOperations = ['check', 'nextstep', 'redostep'];
const workReasons = ['accessdenied', 'viewexpired', 'lessonchanged', 'workchanged', 'requestconflict',
    'temporarilyunavailable', 'invalidwidgetdata', 'invalidcontentlink', 'emptyinput',
    'invalidrequest', 'invalidsesskey', 'playerchoosevariant', 'assignmentstale'];
const initialised = new WeakSet();
const maxPhpInt = '9223372036854775807';

const isId = value => typeof value === 'string' && /^[1-9][0-9]*$/.test(value)
    && (value.length < maxPhpInt.length || (value.length === maxPhpInt.length && value <= maxPhpInt));
const isKey = value => typeof value === 'string' && /^[0-9a-f]{64}$/.test(value);
const isNonce = value => typeof value === 'string' && /^[0-9a-f]{32}$/.test(value);
const isVersion = value => Number.isSafeInteger(value) && value >= 0;
const isIndex = value => Number.isSafeInteger(value) && value > 0;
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

const one = (scope, selector) => {
    const matches = scope.querySelectorAll(selector);
    return matches.length === 1 ? matches[0] : null;
};

const readPreferences = json => {
    const values = JSON.parse(json);
    if (!values || Object.keys(values).length !== preferenceFlags.length
            || !preferenceFlags.every(flag => typeof values[flag] === 'boolean')) {
        throw new Error('Invalid lesson preferences');
    }
    return values;
};

const controlTitle = control => (control?.querySelector('[data-sl-card-title-text]') ?? control)?.textContent.trim();

const encodeChoices = choices => [...choices].sort(([left], [right]) => compareIds(left, right))
    .map(([block, branch]) => `${block}.${branch}`).join(',');

/**
 * Разбирает канонический список десятичных пар без числового округления.
 *
 * @param {string} value Строка маршрута Moodle.
 * @returns {Map<string, string>}
 */
const decodeChoices = value => {
    const choices = new Map();
    for (const pair of value ? value.split(',') : []) {
        const [block, branch, extra] = pair.split('.');
        if (extra !== undefined || !isId(block) || !isId(branch) || choices.has(block)) {
            throw new Error('Invalid lesson selection');
        }
        choices.set(block, branch);
    }
    return choices;
};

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
            || keys.some(key => !['id', 'page', 'variant', 'assignment'].includes(key))) {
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
    if (field.matches(answerEditor)) {
        return initial ? {textvalue: field.defaultValue, textformat: Number(field.dataset.slTextFormat)} : AnswerEditor.read(field);
    }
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
    if (field.matches(answerEditor)) {
        return AnswerEditor.restore(field, value);
    }
    if (field.matches('select') && Array.isArray(value) && value.every(item => [...field.options].some(o => o.value === item))) {
        [...field.options].forEach(option => {
            option.selected = value.includes(option.value);
        });
    } else if (field.matches('[type="radio"], [type="checkbox"]') && typeof value === 'boolean') {
        field.checked = value;
    } else if (field.matches('textarea, [type="text"]') && typeof value === 'string') {
        field.value = value;
    }
    return true;
};

/**
 * Проверяет действующую панель пути независимо от раскрытия карточек и фильтра.
 *
 * @param {HTMLElement} element Узел в области урока.
 * @param {object|null} choice Новый выбор, который ещё не установлен в DOM.
 * @returns {boolean}
 */
const activePath = (element, choice = null) => {
    for (let branch = element.closest(panel); branch; branch = branch.parentElement.closest(panel)) {
        const block = branch.closest(variant);
        const selected = choice?.block === block ? choice.branch : block?.dataset.slSelectedBranch;
        if (branch.dataset.slBranch !== selected) {
            return false;
        }
    }
    return true;
};

/**
 * Выбирает только узлы текущего владельца и, при применимости, шага.
 *
 * @param {HTMLElement} owner Авторизованная оболочка упражнения.
 * @param {HTMLElement|null} step Точечная область текущего шага.
 * @param {string} selector Нужные элементы.
 * @param {object|null} choice Новый выбор, если проверяется предлагаемый маршрут.
 * @returns {HTMLElement[]}
 */
const workNodes = (owner, step, selector, choice = null) => {
    const scope = step ?? owner;
    return [...(scope.matches(selector) ? [scope] : []), ...scope.querySelectorAll(selector)].filter(element =>
        element.closest(workOwner) === owner && (!step || element.closest(workStep) === step)
        && (selector === answerKey || !element.closest(answerKey)) && activePath(element, choice));
};

/**
 * Снимает исходный номер и значение одного нативного поля.
 *
 * @param {HTMLElement} field Редактируемый контрол виджета.
 * @param {WeakSet<HTMLElement>} dirty Текстовые поля с пользовательским вводом.
 * @returns {object|null}
 */
const workValue = (field, dirty) => {
    if (field.matches(textField)) {
        const inputindex = Number(field.dataset.slInputIndex);
        const value = field.matches(answerEditor) ? AnswerEditor.read(field) : {textvalue: field.value};
        return isIndex(inputindex) && (value.textvalue !== '' || dirty.has(field)) ? {inputindex, ...value} : null;
    }
    const inputindex = Number(field.closest('fieldset[data-sl-input-index]')?.dataset.slInputIndex);
    const choiceindex = Number(field.dataset.slChoiceIndex);
    return field.checked && isIndex(inputindex) && isIndex(choiceindex) ? {inputindex, choiceindex} : null;
};

/**
 * Снимает значения одного размещаемого виджета в порядке его мест.
 *
 * @param {HTMLElement} root Редактируемая разметка ordering.
 * @returns {object[]}
 */
const workPlacements = root => {
    const [state] = Ordering.capture(root);
    if (!state) {
        return [];
    }
    const grouped = root.dataset.slOrderingMode === 'groups';
    return state.destinations.flatMap(({choiceindex, items}) => items.map((inputindex, i) => grouped
        ? {inputindex, choiceindex, placeindex: i + 1} : {inputindex, choiceindex}));
};

/**
 * Собирает точные исходные координаты без недоступных панелей и истории.
 *
 * @param {HTMLElement} owner Авторизованная задача.
 * @param {HTMLElement|null} step Текущий шаг для промежуточного действия.
 * @param {WeakSet<HTMLElement>} dirty Текстовые поля с пользовательским вводом.
 * @returns {object[]}
 */
const workInput = (owner, step, dirty) => workNodes(owner, step, widget).flatMap(node => {
    const owns = control => control.closest(widget) === node && !control.closest(answerKey) && activePath(control);
    const values = [...node.querySelectorAll('[data-sl-field]:not(:disabled):not([readonly])')]
        .filter(owns).map(field => workValue(field, dirty)).filter(Boolean);
    node.querySelectorAll('[data-sl-ordering-editable="true"]').forEach(ordering => {
        if (owns(ordering)) {
            values.push(...workPlacements(ordering));
        }
    });
    return values.length ? [{nodeid: node.dataset.slNodeSource, values}] : [];
});

/**
 * Читает слоты готового ответа в инертном шаблоне без скриптов.
 *
 * @param {string} html Серверная разметка разрешённой области.
 * @param {string} selector Ожидаемый корень конверта.
 * @returns {HTMLElement}
 */
const readWorkHtml = (html, selector) => {
    if (typeof html !== 'string') {
        throw new Error('Missing lesson work fragment');
    }
    const template = document.createElement('template');
    template.innerHTML = html;
    template.content.querySelectorAll('script').forEach(script => script.remove());
    const frame = template.content.firstElementChild;
    if (template.content.childElementCount !== 1 || !frame?.matches(selector)) {
        throw new Error('Invalid lesson work fragment');
    }
    return frame;
};

/**
 * Вставляет проверенную карточку без повторного разбора начального перевода строки textarea.
 * @param {HTMLElement} owner Прежняя карточка.
 * @param {HTMLElement} card Карточка из инертного шаблона.
 */
const replaceWorkCard = (owner, card) => {
    const parent = owner.parentNode;
    const next = owner.nextSibling;
    Templates.replaceNode(owner, '', '');
    parent.insertBefore(card, next);
    notifyFilterContentUpdated([card]);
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
            const filtered = hide && !element.hasAttribute('data-sl-work-keep-open')
                && (group ? group.material && !group.visible : followsHiddenExercise);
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
        slBranchKey: branchKey, slReason: reason, slAssignmentId: assignment = ''} = fragment.dataset;
    const url = lessonUrl(fragment.dataset.slCanonicalUrl, view, request.cmid);
    if (fragment.dataset.slCmid !== request.cmid || fragment.dataset.slNavigationMode !== request.navigationmode
            || block !== request.block || !['selected', 'denied', 'refresh'].includes(outcome) || page && !isKey(page)
            || (outcome === 'selected' ? branch !== request.branch : !!branch)
            || (outcome === 'selected' && request.assignment && assignment !== request.assignment)) {
        throw new Error('Invalid lesson fragment route');
    }
    if (outcome === 'refresh') {
        if (fragment.dataset.slCanonicalUrl && !isRefreshUrl(url, page)) {
            throw new Error('Invalid lesson refresh route');
        }
        return {outcome, url};
    }
    return readReplacement(fragment, request, {outcome, branchKey, navKey, url, page, reason, assignment});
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
    const viewKeys = readMap(fragment.dataset.slViewKeys, isKey);
    const target = one(fragment, ':scope > [data-sl-fragment-target]');
    const {slViewNonce: viewnonce, slBaseViewNonce: baseviewnonce,
        slAssignmentChoices: assignments = ''} = fragment.dataset;
    const expectedAssignments = decodeChoices(request.assignments);
    if (outcome === 'denied' && request.assignment) {
        expectedAssignments.delete(request.block);
    }
    if (page !== request.page || baseviewnonce !== request.viewnonce
            || (request.assignment ? !isNonce(viewnonce) : viewnonce !== request.viewnonce)
            || assignments !== encodeChoices(expectedAssignments) || (url?.searchParams.get('assignment') ?? '') !== assignments
            || !target || !isKey(navKey) || (branchKey && !isKey(branchKey))
            || keepKeys.get(request.block) !== request.keepKey || !isCanonical(url, page, choices)
            || (outcome === 'selected' ? choices.get(request.block) !== request.branch : choices.has(request.block))) {
        throw new Error('Invalid lesson fragment scope');
    }
    fragment.querySelectorAll('script').forEach(script => script.remove());
    const slots = [...fragment.children].filter(element => element.matches(
        '[data-sl-fragment-select], [data-sl-fragment-nav], [data-sl-fragment-footer], [data-sl-fragment-statistics]',
    ));
    const changed = navKey !== request.navKey;
    const slotKind = request.navigationmode === 'panel' ? 'select' : 'nav';
    const navigation = one(fragment, `:scope > [data-sl-fragment-${slotKind}]`);
    const footer = one(fragment, ':scope > [data-sl-fragment-footer]');
    const statistics = one(fragment, ':scope > [data-sl-fragment-statistics]');
    const expectsStatistics = outcome === 'selected';
    const expectedSlots = (changed ? 2 : 0) + Number(expectsStatistics);
    if (Boolean(statistics) !== expectsStatistics || slots.length !== expectedSlots || (changed && (!navigation || !footer))) {
        throw new Error('Invalid lesson fragment slots');
    }
    return {...metadata, choices, keepKeys, viewKeys, target, assignments, viewnonce, navigation, footer, statistics,
        preferences: readPreferences(fragment.dataset.slPlayerPreferences)};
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
        this.assignments = root.dataset.slAssignmentChoices ?? '';
        this.materialRequests = new WeakSet();
        this.navKey = root.dataset.slNavKey;
        this.protected = root.querySelector('[data-sl-protected]');
        this.scope = this.protected.querySelector(':scope > [data-sl-scope]');
        this.exit = root.querySelector('[data-sl-exit]');
        this.status = root.querySelector('[data-sl-status]');
        this.heading = document.getElementById(`smoothlingua-page-title-${this.cmid}`);
        this.title = document.getElementById(`smoothlingua-lesson-title-${this.cmid}`)?.closest('h1')
            ?? (root.hasAttribute('data-sl-core-lesson-title') ? one(document, 'header[data-for="page-heading"] h1') : null);
        this.navigationMode = root.dataset.slNavigationMode;
        this.navSelector = this.navigationMode === 'contents'
            ? `[data-sl-nav="${this.cmid}"][data-sl-cmid="${this.cmid}"]`
            : `[data-sl-page-select][data-sl-cmid="${this.cmid}"]`;
        this.settings = one(document, `[data-sl-settings][data-sl-cmid="${this.cmid}"]`);
        this.statisticsSelector = `[data-sl-statistics][data-sl-cmid="${this.cmid}"]`;
        this.footer = one(this.protected, `:scope > [data-sl-footer-navigation][data-sl-cmid="${this.cmid}"]`);
        this.preferenceValues = readPreferences(root.dataset.slPlayerPreferences);
        this.confirmedSubtitles = this.preferenceValues.subtitles;
        this.disclosureVersions = {card: 0, media: 0};
        this.preferenceSeen = new Map();
        this.editorRequests = new WeakSet();
        this.requestSequence = 0;
        this.statisticsSequence = 0;
        this.goId = `smoothlingua-page-go-${this.cmid}`;
        this.canonical = lessonUrl(root.dataset.slCanonicalUrl, view, this.cmid) ?? view;
        this.pendingBlocks = new Map();
        this.memory = new Map();
        this.dirty = new WeakSet();
        this.workRetries = new Map();
        this.workFeedback = new WeakMap();
        this.workVariantReads = new Map();
        this.workVariantDrafts = new Map();
        this.viewnonce = root.dataset.slViewNonce ?? '';
        this.contentid = root.dataset.slContentId;
        this.checkUrl = new URL('check.php', view);
        this.workEnabled = isNonce(this.viewnonce) && isId(this.contentid) && !!root.dataset.slSesskey
            && this.checkUrl.href === root.dataset.slCheckUrl;
        this.preferences = new Map();
        this.intent = 0;
        this.statusVersion = 0;
        this.exited = false;
        this.suspended = false;
    }

    /** Привязывает обработчики один раз, включая внешнее оглавление Moodle. */
    bind() {
        this.bindPreferences();
        this.mountEditors(this.root);
        this.requestEditors(this.root);
        const announce = message => this.announce(message);
        Media.bind(this.root, announce, this.confirmedSubtitles);
        Ordering.bind(this.root, announce);
        this.promoteTabs(this.root);
        this.enableWork(this.root);
        this.materialObserver = new MutationObserver(() => this.confirmMaterialViews());
        this.materialObserver.observe(this.root, {attributes: true, attributeFilter: ['hidden'], childList: true, subtree: true});
        window.requestAnimationFrame(() => {
            this.restoreAssignmentFocus();
            this.confirmMaterialViews();
        });
        this.root.addEventListener('input', event => this.editWork(event.target));
        this.root.addEventListener('smoothlingua:orderingchange', event => this.editWork(event.target));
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
        this.root.addEventListener('submit', event => this.submit(event), {capture: true});
        window.addEventListener('focus', () => this.refreshStatistics());
        window.addEventListener('pagehide', () => this.pagehide());
        window.addEventListener('pageshow', event => {
            if (event.persisted && this.suspended) {
                this.visit(this.canonical);
            }
        });
    }

    /** Восстанавливает фокус и объявляет состояние по точному якорю текущего состава. */
    restoreAssignmentFocus() {
        let keyboardSwap = null;
        try {
            keyboardSwap = sessionStorage.getItem(keyboardSwapKey);
            sessionStorage.removeItem(keyboardSwapKey);
        } catch {
            // Обычное восстановление работает и при недоступном хранилище браузера.
        }
        const current = lessonUrl(window.location.href, this.view, this.cmid);
        if (!this.live() || this.exited || !current?.hash || !this.assignments
                || current.searchParams.get('page') !== this.page || current.searchParams.get('assignment') !== this.assignments) {
            return;
        }
        const link = document.getElementById(current.hash.slice(1));
        const row = link?.closest('[data-sl-assignment-row]');
        if (!row || !this.root.contains(row) || !link.matches('a[aria-current="true"]') || !isVisible(link)) {
            return;
        }
        const target = lessonUrl(link.href, this.view, this.cmid);
        if (target?.hash !== current.hash || target.searchParams.get('assignment') !== this.assignments) {
            return;
        }
        const notice = row.querySelector(':scope > [role="status"]')?.textContent.trim();
        const active = document.activeElement;
        if (!active || active === document.body || active === document.documentElement || active === link) {
            this.focus(link);
            if (notice && document.activeElement === link && keyboardSwap === `${this.page}${current.hash}`
                    && performance.getEntriesByType('navigation')[0]?.redirectCount > 0
                    && lessonUrl(document.referrer, this.view, this.cmid)) {
                this.keepAssignmentFocus(link, current.href, notice);
            }
        }
        this.announce(notice);
    }

    /**
     * Запоминает адрес только для клавиатурной активации штатной формы обмена.
     * @param {MouseEvent} event Нативная активация кнопки формы.
     */
    rememberKeyboardSwap(event) {
        const form = event.target.closest('button[type="submit"]')?.form;
        const link = form?.closest('[data-sl-assignment-row]')?.querySelector(assignmentLink);
        const action = form?.getAttribute('action');
        const endpoint = new URL('assignmentaction.php', this.view).href;
        if (!event.isTrusted || !link || !action || new URL(action, document.baseURI).href !== endpoint
                || !form.querySelector('input[name="action"][value="swap_roles"]')) {
            return;
        }
        try {
            sessionStorage.removeItem(keyboardSwapKey);
            if (event.detail === 0) {
                sessionStorage.setItem(keyboardSwapKey, `${this.page}#${link.id}`);
            }
        } catch {
            // Результат формы не зависит от возможности запомнить фокус.
        }
    }

    /**
     * Однократно возвращает фокус, если загрузка перенесла его на кнопку вне урока.
     * @param {HTMLElement} link Проверенная ссылка текущего состава.
     * @param {string} href Адрес результата штатной формы.
     * @param {string} notice Сообщение в подтверждённой строке состава.
     */
    keepAssignmentFocus(link, href, notice) {
        const controller = new AbortController();
        const {signal} = controller;
        const stop = () => controller.abort();
        const timer = window.setTimeout(stop, 1000);
        const confirmed = getString('assignmentconfirmed', component).then(message => notice === message).catch(() => false);
        signal.addEventListener('abort', () => window.clearTimeout(timer), {once: true});
        const options = {capture: true, passive: true, signal};
        ['keydown', 'pointerdown', 'click', 'wheel'].forEach(type => document.addEventListener(type, stop, options));
        window.addEventListener('pagehide', stop, {signal});
        document.addEventListener('focusin', event => {
            const target = event.target;
            if (target === link) {
                return;
            }
            if (!(target instanceof HTMLButtonElement) || this.root.contains(target) || target.closest('[role="dialog"], dialog')) {
                stop();
                return;
            }
            confirmed.then(accepted => {
                window.requestAnimationFrame(() => {
                    const restore = accepted && !signal.aborted && this.live() && !this.exited && window.location.href === href
                        && document.activeElement === target && this.root.contains(link) && link.matches('a[aria-current="true"]');
                    stop();
                    if (restore) {
                        this.focus(link);
                    }
                });
                return;
            });
        }, options);
    }

    /** Подтверждает только форму действительно показанной панели. */
    confirmMaterialViews() {
        if (!this.live() || this.exited) {
            return;
        }
        this.root.querySelectorAll('form[data-sl-material-view]').forEach(form => {
            if (!this.materialRequests.has(form) && isVisible(form)) {
                this.materialRequests.add(form);
                this.confirmMaterialView(form);
            }
        });
    }

    /**
     * Отправляет штатные поля той же POST-формы, не меняя открытый ввод упражнений.
     *
     * @param {HTMLFormElement} form Форма показанного материала.
     */
    async confirmMaterialView(form) {
        const button = form.querySelector('button[type="submit"]');
        const status = form.querySelector('[data-sl-material-status]');
        const refresh = form.querySelector('[data-sl-material-refresh]');
        const target = form.getAttribute('action');
        const action = new URL('assignmentaction.php', this.view);
        if (!target || new URL(target, this.view).href !== action.href || !button || !status || !refresh) {
            return;
        }
        const scope = this.statisticsScope();
        const body = new URLSearchParams(new FormData(form));
        body.set('response', 'json');
        try {
            const response = await fetch(action, {method: 'POST', credentials: 'same-origin', body});
            const result = await response.json();
            if (!this.live() || this.exited || !form.isConnected || this.viewnonce !== scope.nonce
                    || this.canonical.href !== scope.branch) {
                return;
            }
            const url = lessonUrl(result.url, this.view, this.cmid);
            if (url) {
                refresh.href = url.href;
                refresh.hidden = false;
            }
            if (response.ok && ['recorded', 'already_recorded'].includes(result.status)) {
                status.textContent = await getString('assignmentmaterialviewed', component);
                button.hidden = true;
                if (this.acceptsStatistics(scope)) {
                    this.refreshStatistics();
                }
                return;
            }
            const reason = result.status === 'stale' ? 'assignmentstale' : 'temporarilyunavailable';
            status.textContent = await getString(reason, component);
        } catch {
            if (this.live() && form.isConnected) {
                status.textContent = await getString('temporarilyunavailable', component);
            }
        }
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
        const owner = toggle.closest(workOwner);
        if (!open && owner?.dataset.slWorkKeepOpen && toggle === owner.querySelector(disclosure)) {
            delete owner.dataset.slWorkKeepOpen;
            this.refreshFilter();
        }
        this.say(open ? 'playeropened' : 'playerclosed', controlTitle(toggle), paused);
    }

    /**
     * Сначала возвращает фокус, потом скрывает только изменившиеся видимые диапазоны.
     *
     * @param {HTMLElement|null} filter Переключатель, запустивший фильтр.
     * @returns {boolean}
     */
    refreshFilter(filter = null) {
        const hidden = new Map();
        const view = projectScope(this.scope, this.preferenceValues.hidecompleted, hidden);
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
            const lists = getOwned(block, tablist);
            if (lists.length === 0) {
                continue;
            }
            lists.forEach(list => list.setAttribute('role', 'tablist'));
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
        const pending = this.workVariantReads.get(link?.closest(workOwner));
        if (link && !this.movingFocus && link !== this.pointerTab
                && (link.getAttribute('aria-selected') !== 'true' || (pending && pending.link !== link))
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
            const pending = this.workVariantReads.get(next.closest(workOwner));
            if (next.getAttribute('aria-selected') !== 'true' || (this.request?.link !== next && this.pendingBlocks.size)
                    || (pending && pending.link !== next)) {
                this.selectVariant(next);
            }
        }
    }

    /** @param {HTMLElement} link Вкладка в действующем селекторе. */
    selectVariant(link) {
        const block = link.closest(variant);
        const selectedPanel = block && controlled(block, link);
        if (!selectedPanel || !isVisible(link)) {
            return;
        }
        if (block.matches(managed)) {
            this.selectManaged(block, link);
            return;
        }
        const owner = block.closest(`${workOwner}[data-sl-work-interactive]`);
        if (this.workEnabled && owner && block.closest(workOwner) === owner && !block.closest(answerKey)) {
            this.selectWorkVariant(owner, block, link);
            return;
        }
        if (link.getAttribute('aria-selected') === 'true') {
            return;
        }
        this.invalidateWork(block);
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
        const filterPaused = this.refreshFilter();
        this.requestEditors(selectedPanel);
        this.say('playerselected', controlTitle(link), filterPaused || paused);
    }

    /** @param {MouseEvent} event Активация в уроке или его боковом оглавлении. */
    click(event) {
        if (event.defaultPrevented || event.button !== 0 || !unmodified(event) || !this.live()) {
            return;
        }
        if (this.root.contains(event.target) && !this.exited) {
            this.rememberKeyboardSwap(event);
            const action = event.target.closest(workAction);
            if (action) {
                this.startWork(action);
                return;
            }
            const retryVariant = event.target.closest('[data-sl-work-variant-retry]');
            if (retryVariant) {
                const request = this.workVariantReads.get(retryVariant.closest(workOwner));
                if (request && !request.pending) {
                    this.selectWorkVariant(request.owner, request.block, request.link);
                }
                return;
            }
            const retry = event.target.closest('[data-sl-work-retry]');
            if (retry) {
                const request = this.workRetries.get(retry.closest(workOwner));
                if (request && retry.closest('[data-sl-work-slot]') === request.slot && this.acceptsWork(request)) {
                    this.sendWork(request);
                }
                return;
            }
            const toggle = event.target.closest(disclosure);
            if (toggle) {
                this.setDisclosure(toggle, toggle.getAttribute('aria-expanded') !== 'true');
                return;
            }
            const composition = event.target.closest(assignmentLink);
            if (composition && sameTab(composition) && this.workEnabled) {
                const block = composition.closest(managed);
                if (block && controlled(block, composition)) {
                    event.preventDefault();
                    this.selectManaged(block, composition);
                    return;
                }
            }
            const link = event.target.closest(tab);
            if (link && (!link.matches('a') || sameTab(link))) {
                event.preventDefault();
                this.pointerTab = null;
                this.selectVariant(link);
                return;
            }
        }
        const link = event.target.closest('a[href]');
        const nav = one(document, this.navSelector);
        const ownLink = nav?.contains(link) || this.footer?.contains(link)
            || (link && this.root.contains(link) && lessonUrl(link.href, this.view, this.cmid));
        if (!this.exited && link && sameTab(link) && ownLink && this.preferencesPending()) {
            event.preventDefault();
            const url = link.href;
            this.deferNavigation(() => window.location.assign(url));
        }
    }

    /** @param {Event} event Изменение поля виджета. */
    change(event) {
        const field = event.target;
        if (field.matches(editable) && isEditable(field)) {
            this.editWork(field);
            this.say('playeranswerchanged');
        }
    }

    /** @param {HTMLElement} scope Новая допущенная разметка с нативными действиями. */
    enableWork(scope) {
        if (this.workEnabled) {
            scope.querySelectorAll(workAction).forEach(button => {
                button.disabled = false;
            });
        }
    }

    /** @param {HTMLElement} scope Выданная область полей. */
    mountEditors(scope) {
        AnswerEditor.mount(scope, field => this.editWork(field));
    }

    /**
     * Сохраняет исходный черновик при изменившемся формате подстановки.
     *
     * @param {HTMLElement} field Поле текущей выдачи.
     * @param {object} pair Несовместимая пара.
     */
    retainEditorDraft(field, pair) {
        const owner = field.closest(workOwner);
        if (!owner) {
            return;
        }
        const route = this.workChoices(owner);
        const key = this.workDraftKey(owner.dataset.slWorkOwner, route);
        const history = this.workVariantDrafts.get(key) ?? this.captureWorkDraft(owner);
        const value = history.values.find(entry => entry.id === fieldAddress(field));
        if (value) {
            value.value = pair;
            value.dirty = true;
        }
        this.workVariantDrafts.set(key, history);
    }

    /**
     * Возвращает проверяемые координаты редактора без отправки HTML и физического ID.
     *
     * @param {HTMLTextAreaElement} field Новое поле.
     * @returns {object|null}
     */
    editorCoordinates(field) {
        const owner = field.closest(workOwner);
        const node = field.closest('[data-sl-editor-node]');
        const candidateStep = field.closest(workStep);
        const step = owner?.contains(candidateStep) ? candidateStep : null;
        const mount = node?.dataset.slEditorMount;
        const nodeid = node?.dataset.slEditorNode;
        const ownerid = owner?.dataset.slWorkOwner;
        const stepid = step?.dataset.slWorkStep ?? null;
        const workversion = Number(owner?.dataset.slWorkVersion);
        if (!isId(ownerid) || !isId(nodeid) || !isNonce(mount) || !isVersion(workversion)
                || String(workversion) !== owner.dataset.slWorkVersion
                || (step && (!isId(stepid) || !step.hasAttribute('data-sl-active-work-step'))) || !activePath(field)) {
            return null;
        }
        const {managedchoices, freechoices, missing} = this.workChoices(owner);
        return missing ? null : {ownerid, nodeid, stepid, workversion, mount, managedchoices, freechoices};
    }

    /** @param {HTMLElement} scope Вновь смонтированная допущённая область. */
    requestEditors(scope) {
        if (!this.live() || this.exited || !this.workEnabled) {
            return;
        }
        const batch = [];
        scope.querySelectorAll(answerEditor).forEach(field => {
            if (!field.matches(':disabled, [readonly]') && field.dataset.slAnswerEditor !== 'textarea'
                    && !field.closest('[data-sl-editor-registered]') && !this.editorRequests.has(field)) {
                const coordinates = this.editorCoordinates(field);
                if (coordinates) {
                    batch.push({field, coordinates});
                    this.editorRequests.add(field);
                }
            }
        });
        for (let index = 0; index < batch.length; index += 32) {
            this.loadEditors(batch.slice(index, index + 32));
        }
    }

    /** @param {object[]} batch Один пакет актуальных редакторов. */
    loadEditors(batch) {
        const {viewnonce, page, contentid, assignments, cmid} = this;
        const fields = batch.map(({coordinates}) => coordinates);
        const releasePending = () => batch.forEach(({field}) => this.editorRequests.delete(field));
        Fragment.loadFragment(component, 'answer_editors', this.root.dataset.slContextid, {
            viewnonce, page, contentid, fields: JSON.stringify(fields), ...(assignments ? {assignment: assignments} : {}),
        }).done((html, javascript) => {
            if (!this.live() || this.exited || this.viewnonce !== viewnonce || this.assignments !== assignments
                    || !batch.every(({field, coordinates}) => this.root.contains(field)
                        && JSON.stringify(this.editorCoordinates(field)) === JSON.stringify(coordinates))) {
                // Скрытая локальная ветвь остаётся в DOM и при повторном выборе может запросить редактор.
                releasePending();
                return;
            }
            try {
                const marker = readWorkHtml(html, '[data-sl-answer-editors]');
                const children = [...marker.children];
                if (marker.dataset.slCmid === cmid && marker.dataset.slPage === page
                        && marker.dataset.slContentId === contentid && marker.dataset.slViewNonce === viewnonce
                        && children.length === fields.length && typeof javascript === 'string'
                        && children.every((child, index) => child.dataset.slEditorMount === fields[index].mount)) {
                    Templates.runTemplateJS(javascript);
                }
            } catch {
                // Нативное поле сохраняет черновик и остаётся доступным.
            }
        }).fail(releasePending);
    }

    /** @param {HTMLElement} target Пользовательский ввод в текущем дереве. */
    editWork(target) {
        if (target.matches(textField)) {
            this.dirty.add(target);
        }
        const owner = target.closest(workOwner);
        const request = this.workRetries.get(owner);
        if (request && (!request.step || target.closest(workStep) === request.step)) {
            this.workRetries.delete(owner);
            this.clearWorkFeedback(request.slot);
        }
        if (target.matches('[data-sl-work-invalid]')) {
            target.removeAttribute('aria-invalid');
            target.removeAttribute('data-sl-work-invalid');
        }
    }

    /** @param {HTMLElement} block Блок, относительно которого началось другое намерение выбора. */
    invalidateWork(block) {
        for (const [owner, request] of this.workRetries) {
            if (request.blocks.includes(block)) {
                this.workRetries.delete(owner);
                this.clearWorkFeedback(request.slot);
            }
        }
        if (this.workRequest?.blocks.includes(block)) {
            this.workRequest.invalidated = true;
            this.setWorkBusy(this.workRequest, false);
        }
    }

    /**
     * Снимает подтверждённые выбранные пары на пути и внутри владельца.
     *
     * @param {HTMLElement} owner Упражнение из действующего дерева.
     * @param {object|null} choice Новый выбор, который ещё не установлен в DOM.
     * @returns {object} Пары, живые блоки и подпись их актуальных guards.
     */
    workChoices(owner, choice = null) {
        const blocks = workNodes(owner, null, variant, choice);
        for (let branch = owner.closest(panel); branch; branch = branch.parentElement.closest(panel)) {
            blocks.push(branch.closest(variant));
        }
        const managedchoices = [];
        const freechoices = [];
        const keys = [];
        let missing = false;
        for (const block of blocks) {
            const {slBlock: blockid, slViewKey: viewkey,
                slKeepKey: keepkey, slBranchKey: branchkey} = block.dataset;
            const branchid = choice?.block === block ? choice.branch : block.dataset.slSelectedBranch;
            const panels = getOwned(block, panel);
            keys.push([blockid, branchid, viewkey, keepkey, branchkey]);
            if (this.pendingBlocks.has(block)) {
                missing = true;
            } else if (isId(blockid) && isId(branchid) && panels.some(item => item.dataset.slBranch === branchid)) {
                if (block.matches(managed)) {
                    if (!isKey(viewkey)) {
                        missing = true;
                        continue;
                    }
                    managedchoices.push({blockid, branchid, viewkey});
                } else {
                    freechoices.push({blockid, branchid});
                }
            } else if (panels.some(item => [...item.querySelectorAll(`${widget}, ${workStep}`)]
                .some(element => element.closest(workOwner) === owner && !element.closest(answerKey)))) {
                missing = true;
            }
        }
        const ordered = (left, right) => compareIds(left.blockid, right.blockid);
        managedchoices.sort(ordered);
        freechoices.sort(ordered);
        return {managedchoices, freechoices, blocks, key: JSON.stringify(keys), missing};
    }

    /**
     * Запрашивает состояние одной работы для нового свободного маршрута без изменения URL.
     *
     * @param {HTMLElement} owner Текущий общий владелец.
     * @param {HTMLElement} block Целевой свободный блок.
     * @param {HTMLElement} link Выбранная вкладка.
     */
    selectWorkVariant(owner, block, link) {
        const previous = this.workVariantReads.get(owner);
        if (previous?.pending && previous.link === link) {
            return;
        }
        if (previous) {
            this.finishWorkVariant(previous);
        }
        if (link.getAttribute('aria-selected') === 'true') {
            return;
        }
        const branch = link.dataset.slBranch;
        const ownerid = owner.dataset.slWorkOwner;
        const status = workNodes(owner, null, '[data-sl-work-variant-status]')[0];
        if (!status || !isId(branch) || !isId(ownerid) || !isKey(this.page)) {
            return;
        }
        this.invalidateWork(block);
        const route = this.workChoices(owner);
        const {managedchoices, freechoices} = this.workChoices(owner, {block, branch});
        const request = {owner, ownerid, block, link, branch, route, status, pending: true,
            version: owner.dataset.slWorkVersion, contentid: this.contentid, viewnonce: this.viewnonce,
            preferenceStamp: this.preferenceStamp()};
        request.locked = workNodes(owner, null, workAction).filter(button => !button.disabled);
        request.locked.forEach(button => {
            button.disabled = true;
        });
        this.workVariantReads.set(owner, request);
        owner.setAttribute('aria-busy', 'true');
        this.focus(link);
        this.workVariantStatus(request);
        Fragment.loadFragment(component, 'work_variant', this.root.dataset.slContextid, {
            page: this.page, contentid: this.contentid, ownerid, viewnonce: this.viewnonce,
            managedchoices: JSON.stringify(managedchoices), freechoices: JSON.stringify(freechoices),
            ...(this.assignments ? {assignment: this.assignments} : {}),
        }).done((html, fragmentJavascript) => this.receiveWorkVariant(request, html, fragmentJavascript))
            .fail(() => this.workVariantFailure(request));
    }

    /** @param {object} request Чтение карточки. @returns {boolean} */
    acceptsWorkVariant(request) {
        const {owner, link, block} = request;
        return this.live() && !this.exited && this.workVariantReads.get(owner) === request && this.root.contains(owner)
            && owner.contains(link) && link.closest(variant) === block && link.dataset.slBranch === request.branch
            && activePath(block) && owner.dataset.slWorkVersion === request.version
            && this.root.dataset.slContentId === request.contentid && this.root.dataset.slViewNonce === request.viewnonce
            && this.workChoices(owner).key === request.route.key;
    }

    /**
     * Обновляет только статус чтения прежней карточки, сохраняя её содержимое.
     *
     * @param {object} request Чтение текущей карточки.
     * @param {URL|null} url Безопасный адрес при отказе.
     * @param {string} reason Готовое серверное сообщение.
     */
    workVariantStatus(request, url = null, reason = '') {
        const {status, pending} = request;
        const message = status.querySelector('[data-sl-work-variant-message]');
        const refresh = status.querySelector('[data-sl-work-variant-refresh]');
        const retry = status.querySelector('[data-sl-work-variant-retry]');
        message.textContent = pending ? message.dataset.slLoading : reason || message.dataset.slFailure;
        if (url) {
            refresh.href = url.href;
        }
        refresh.hidden = !url;
        retry.hidden = pending || !!url;
        status.hidden = false;
        if (!pending) {
            this.focus(url ? refresh : retry);
        }
        this.announce(message.textContent);
    }

    /** @param {object} request Завершившееся или вытесненное чтение. */
    finishWorkVariant(request) {
        if (this.workVariantReads.get(request.owner) !== request) {
            return;
        }
        this.workVariantReads.delete(request.owner);
        request.owner.removeAttribute('aria-busy');
        request.status.hidden = true;
        request.locked.forEach(button => {
            button.disabled = false;
        });
    }

    /**
     * @param {object} request Чтение карточки.
     * @param {URL|null} url Безопасный маршрут.
     * @param {string} reason Причина.
     */
    workVariantFailure(request, url = null, reason = '') {
        if (!this.acceptsWorkVariant(request)) {
            this.finishWorkVariant(request);
            return;
        }
        request.pending = false;
        request.owner.removeAttribute('aria-busy');
        this.workVariantStatus(request, url, reason);
    }

    /**
     * Принимает только карточку последнего намерения по живому селектору.
     *
     * @param {object} request Изолированное чтение рабочего маршрута.
     * @param {string} html Инертная разметка из Fragment API.
     * @param {string} fragmentJavascript Служебные требования Core.
     */
    receiveWorkVariant(request, html, fragmentJavascript) {
        if (!this.acceptsWorkVariant(request)) {
            this.finishWorkVariant(request);
            return;
        }
        try {
            if (typeof fragmentJavascript !== 'string') {
                throw new Error('Invalid lesson work variant requirements');
            }
            const frame = readWorkHtml(html, '[data-sl-work-response]');
            if (frame.dataset.slRefreshUrl) {
                const url = this.workRefreshUrl(frame.dataset.slRefreshUrl);
                if (!url || frame.childElementCount > 0) {
                    throw new Error('Invalid lesson work variant refresh');
                }
                this.failRead(url);
                return;
            }
            const card = this.readWorkCard(frame, request.owner, this.page, this.viewnonce);
            const target = workNodes(card, null, variant).find(block => block.id === request.block.id);
            const selected = target && getOwned(target, tab).find(link => link.id === request.link.id);
            if (!target || target.dataset.slSelectedBranch !== request.branch
                    || selected?.getAttribute('aria-selected') !== 'true') {
                throw new Error('Invalid selected lesson work route');
            }
            const preferences = readPreferences(frame.dataset.slPlayerPreferences);
            this.replaceWorkVariant(request, card, preferences);
        } catch {
            this.workVariantFailure(request);
        }
    }

    /**
     * @param {object} request Чтение карточки.
     * @param {HTMLElement} current Серверная карточка выбранного маршрута.
     * @param {object} preferences Эффективные флажки принятой карточки.
     */
    replaceWorkVariant(request, current, preferences) {
        const {owner, ownerid, route} = request;
        const previous = this.workDraftKey(ownerid, route);
        this.workVariantDrafts.set(previous, this.captureWorkDraft(owner));
        const nested = this.workNeighbors(owner, null, true);
        const paused = this.pause(owner);
        const open = owner.hasAttribute('data-sl-work-keep-open');
        this.finishWorkVariant(request);
        Media.dispose(owner);
        AnswerEditor.dispose(owner);
        replaceWorkCard(owner, current);
        this.promoteTabs(current);
        this.enableWork(current);
        const next = this.workDraftKey(ownerid, this.workChoices(current));
        this.restoreWorkDraft(current, this.workVariantDrafts.get(next));
        this.restoreWorkNeighbors(current, nested);
        this.mountEditors(current);
        this.requestEditors(current);
        this.acceptPreferences(request.preferenceStamp, preferences, current);
        if (open && current.dataset.slCompleted === 'true') {
            current.dataset.slWorkKeepOpen = 'true';
        }
        const filterPaused = this.refreshFilter();
        const link = document.getElementById(request.link.id);
        this.focus(link ?? current.querySelector('[data-sl-title]'));
        this.say('playerselected', controlTitle(link), paused || filterPaused);
    }

    /**
     * @param {string} ownerid Владелец.
     * @param {object} route Подтверждённые варианты.
     * @returns {string}
     */
    workDraftKey(ownerid, route) {
        return JSON.stringify([ownerid, route.managedchoices, route.freechoices]);
    }

    /** @param {HTMLElement} owner Открытая карточка маршрута. @returns {object} */
    captureWorkDraft(owner) {
        const values = workNodes(owner, null, '[data-sl-field]').map(field => ({id: fieldAddress(field), value: fieldValue(field),
            dirty: this.dirty.has(field), nodeid: field.closest(widget)?.dataset.slNodeSource}));
        const ordering = workNodes(owner, null, '[data-sl-ordering-editable="true"]').flatMap(root => Ordering.capture(root));
        const disclosures = workNodes(owner, null, disclosureControls).map(toggle => [
            toggle.id || toggle.getAttribute('aria-controls'), toggle.getAttribute('aria-expanded') === 'true',
        ]);
        return {values, ordering, disclosures: new Map(disclosures), disclosureVersions: {...this.disclosureVersions}};
    }

    /**
     * @param {HTMLElement} owner Свежая карточка.
     * @param {object|undefined} draft Черновик того же пути.
     */
    restoreWorkDraft(owner, draft) {
        if (!draft) {
            return;
        }
        this.restoreWorkNeighbors(owner, draft);
        const ownerTitle = owner.querySelector(disclosure);
        workNodes(owner, null, disclosureControls).forEach(toggle => {
            const open = draft.disclosures.get(toggle.id || toggle.getAttribute('aria-controls'));
            const content = controlled(owner, toggle);
            if (toggle !== ownerTitle && content && typeof open === 'boolean' && !toggle.closest(answerKey)
                    && this.canRestoreDisclosure(toggle, draft.disclosureVersions)) {
                toggle.setAttribute('aria-expanded', String(open));
                content.hidden = !open;
            }
        });
    }

    /**
     * Фиксирует одно явное намерение до начала сетевого запроса.
     *
     * @param {HTMLButtonElement} button Активированное учебное действие.
     */
    startWork(button) {
        if (!this.workEnabled || this.workRequest || button.disabled || !isVisible(button)) {
            return;
        }
        const owner = button.closest(workOwner);
        if (this.workVariantReads.has(owner)) {
            return;
        }
        const operation = button.dataset.slWorkAction;
        const step = stepOperations.includes(operation) ? button.closest(workStep) : null;
        const ownerid = owner?.dataset.slWorkOwner;
        const stepid = step?.dataset.slWorkStep;
        const workversion = Number(owner?.dataset.slWorkVersion);
        const slot = button.closest('[data-sl-work-slot]');
        if (!slot || !isId(ownerid) || !isVersion(workversion) || !workOperations.includes(operation)
                || (stepOperations.includes(operation) && (!isId(stepid) || !step.hasAttribute('data-sl-active-work-step')))) {
            return;
        }
        this.workRetries.delete(owner);
        this.clearWorkFeedback(slot);
        try {
            const {managedchoices, freechoices, blocks, key, missing} = this.workChoices(owner);
            const request = {owner, step, slot, button, blocks, key};
            if (missing) {
                this.showWorkError(request, {reason: 'playerchoosevariant'});
                return;
            }
            const requestid = [...window.crypto.getRandomValues(new Uint8Array(16))]
                .map(byte => byte.toString(16).padStart(2, '0')).join('');
            const input = button.hasAttribute('data-sl-work-collect') ? workInput(owner, step, this.dirty) : [];
            const payload = {operation, page: this.page, contentid: this.contentid, ownerid,
                ...(stepid ? {stepid} : {}), managedchoices, freechoices, viewnonce: this.viewnonce, workversion, requestid, input};
            const {slAssignmentId: assignmentid, slPassNo: passno} = owner.dataset;
            if (assignmentid || passno) {
                if (!isId(assignmentid) || !isId(passno)) {
                    throw new Error('Invalid assignment work envelope');
                }
                Object.assign(payload, {assignmentid, passno});
            }
            request.payload = payload;
            request.body = new URLSearchParams({
                id: this.cmid,
                sesskey: this.root.dataset.slSesskey,
                navigationmode: this.navigationMode,
                payload: JSON.stringify(payload),
            });
            this.sendWork(request);
        } catch {
            this.showWorkError({owner, step, slot, button}, {reason: 'playerworkfailed'});
        }
    }

    /** @param {object} request Снимок первоначальной команды и DOM-области. @returns {boolean} */
    acceptsWork(request) {
        const {owner, step, button, payload} = request;
        if (!this.live() || this.exited || request.invalidated || !this.root.contains(button) || !activePath(button)
                || payload.page !== this.root.dataset.slLocator || payload.viewnonce !== this.root.dataset.slViewNonce
                || payload.contentid !== this.root.dataset.slContentId || owner !== button.closest(workOwner)
                || owner.dataset.slWorkOwner !== payload.ownerid || Number(owner.dataset.slWorkVersion) !== payload.workversion
                || (step && (step !== button.closest(workStep) || step.dataset.slWorkStep !== payload.stepid))) {
            return false;
        }
        return this.workChoices(owner).key === request.key;
    }

    /**
     * Блокирует именно отправленную форму, сохраняя значение каждого контрола.
     *
     * @param {object} request Снимок отправляемой команды.
     * @param {boolean} busy Включить ожидание.
     */
    setWorkBusy(request, busy) {
        const {owner, step, slot} = request;
        const region = step ?? owner;
        if (busy) {
            const orderingButtons = '[data-sl-ordering-editable="true"] button[type="button"]';
            const inputs = workNodes(owner, step, `[data-sl-field], ${orderingButtons}`);
            request.locked = [...new Set([...inputs, ...workNodes(owner, null, workAction)])].filter(control => !control.disabled);
            request.locked.forEach(control => {
                control.disabled = true;
            });
            region.setAttribute('aria-busy', 'true');
            slot.querySelector('[data-sl-work-pending]').hidden = false;
        } else if (request.locked) {
            request.locked.forEach(control => {
                control.disabled = false;
            });
            request.locked = null;
            region.removeAttribute('aria-busy');
            slot.querySelector('[data-sl-work-pending]').hidden = true;
        }
    }

    /** @param {object} request Неизменяемый сетевой запрос и его локальная выдача. */
    async sendWork(request) {
        if (this.workRequest || !this.acceptsWork(request)) {
            return;
        }
        request.preferenceStamp = this.preferenceStamp();
        request.statisticsScope = this.statisticsScope();
        this.workRequest = request;
        this.workRetries.delete(request.owner);
        this.clearWorkFeedback(request.slot);
        this.setWorkBusy(request, true);
        this.announce(request.slot.querySelector('[data-sl-work-pending]').textContent.trim());
        try {
            const reply = await fetch(this.checkUrl, {method: 'POST', credentials: 'same-origin', body: request.body});
            const response = await reply.json();
            this.setWorkBusy(request, false);
            if (this.workRequest === request && this.acceptsWork(request)) {
                if (response?.state === 'error') {
                    this.showWorkError(request, response);
                } else if (reply.ok) {
                    if (['accepted', 'replayed'].includes(response?.state)
                            && response.requestid === request.payload.requestid && response.ownerid === request.payload.ownerid) {
                        request.accepted = true;
                    }
                    this.acceptWorkResponse(request, response);
                } else {
                    throw new Error('Invalid lesson work response');
                }
            }
        } catch {
            if (this.workRequest === request && this.acceptsWork(request)) {
                this.setWorkBusy(request, false);
                if (request.accepted) {
                    this.failRead(this.canonical);
                } else {
                    this.showWorkError(request, {reason: 'playerworkfailed', retryable: true, refreshurl: this.canonical.href});
                }
            }
        } finally {
            this.setWorkBusy(request, false);
            if (this.workRequest === request) {
                this.workRequest = null;
            }
        }
    }

    /** @param {HTMLElement} slot Область кнопок, ожидающая подтверждение или повтор. */
    clearWorkFeedback(slot) {
        this.workFeedback.delete(slot);
        slot.querySelector('[data-sl-work-feedback]').hidden = true;
        slot.querySelector('[data-sl-work-retry]').hidden = true;
        slot.querySelector('[data-sl-work-refresh]').hidden = true;
    }

    /** @param {string|null} href Предложенный сервером маршрут. @returns {URL|null} */
    workRefreshUrl(href) {
        try {
            const url = lessonUrl(href, this.view, this.cmid);
            const page = url?.searchParams.get('page') ?? '';
            return (!page || isKey(page)) && isRefreshUrl(url, page) ? url : null;
        } catch {
            return null;
        }
    }

    /**
     * Оставляет форму на месте и показывает применимую локализованную причину.
     *
     * @param {object} request Команда и её текущая область.
     * @param {object} response Локальная либо серверная ошибка.
     */
    showWorkError(request, response) {
        const {owner, slot} = request;
        const feedback = slot.querySelector('[data-sl-work-feedback]');
        const retry = slot.querySelector('[data-sl-work-retry]');
        const refresh = slot.querySelector('[data-sl-work-refresh]');
        const url = this.workRefreshUrl(response.refreshurl) ?? (['denied', 'conflict'].includes(response.kind) ? this.view : null);
        const reason = workReasons.includes(response.reason) ? response.reason : ({requesterror: 'playerworkinputerror',
            lessonerror: 'playerworklessonerror'})[response.kind] ?? 'playerworkfailed';
        if (response.retryable === true) {
            this.workRetries.set(owner, request);
            retry.hidden = false;
        }
        if (url) {
            refresh.href = url.href;
            refresh.hidden = false;
        }
        const status = ++this.statusVersion;
        const current = {};
        this.workFeedback.set(slot, current);
        feedback.hidden = false;
        const content = feedback.querySelector('[data-sl-work-error]');
        content.textContent = feedback.dataset.slWorkFailure;
        getString(reason, component).catch(() => feedback.dataset.slWorkFailure).then(message => {
            if (this.workFeedback.get(slot) !== current || !this.live() || !this.root.contains(slot)) {
                return;
            }
            content.textContent = message;
            const field = this.workErrorField(request, response);
            if (field && response.kind === 'requesterror') {
                field.setAttribute('aria-invalid', 'true');
                field.setAttribute('data-sl-work-invalid', '');
            }
            const heading = (request.step ?? owner).querySelector('[data-sl-title]');
            const fallback = [retry, refresh, request.button, heading].find(element =>
                isVisible(element) && this.root.contains(element) && !element.matches(':disabled'));
            this.focus(field ?? fallback);
            this.writeStatus(status, message);
            return;
        }).catch(() => this.writeStatus(status, content.textContent));
    }

    /**
     * @param {object} request Команда.
     * @param {object} response Ошибка.
     * @returns {HTMLElement|null}
     */
    workErrorField(request, response) {
        const node = workNodes(request.owner, request.step, widget)
            .find(candidate => candidate.dataset.slNodeSource === response.nodeid);
        if (!node) {
            return null;
        }
        const input = isIndex(response.inputindex) ? `[data-sl-input-index="${response.inputindex}"]` : '';
        const choice = isIndex(response.choiceindex) ? ` [data-sl-choice-index="${response.choiceindex}"]` : '';
        const candidate = input ? [...node.querySelectorAll(`${input}${choice}`)].find(isVisible) : null;
        if (candidate?.matches('input, textarea, button')) {
            return candidate;
        }
        if (isVisible(candidate || node)) {
            const target = candidate || node;
            target.tabIndex = -1;
            return target;
        }
        return null;
    }

    /**
     * Проверяет общую оболочку результатов действия и чтения локального варианта.
     *
     * @param {HTMLElement} frame Инертный ответ.
     * @param {HTMLElement} owner Предыдущая карточка.
     * @param {string} page Подтверждённый локатор листа.
     * @param {string} viewnonce Локатор просмотра.
     * @returns {HTMLElement} Проверенная карточка до вставки.
     */
    readWorkCard(frame, owner, page, viewnonce) {
        const card = frame.firstElementChild;
        const current = card?.dataset.slWorkVersion;
        const version = Number(current);
        const pendingChoice = current === '' && !workNodes(card, null, `${workAction}, [data-sl-active-work-step]`).length;
        if (frame.childElementCount !== 1 || frame.dataset.slCmid !== this.cmid
                || frame.dataset.slPage !== page || frame.dataset.slViewNonce !== viewnonce
                || card?.id !== owner.id || card.dataset.slWorkOwner !== owner.dataset.slWorkOwner
                || (!pendingChoice && (!isVersion(version) || current !== String(version)))) {
            throw new Error('Invalid lesson work card');
        }
        return card;
    }

    /**
     * Проверяет версию, идентичность карточки, действия и применимую навигацию.
     *
     * @param {object} request Исходная команда.
     * @param {object} response Серверный ответ.
     */
    acceptWorkResponse(request, response) {
        const {payload, owner} = request;
        if (!['accepted', 'replayed'].includes(response?.state) || response.requestid !== payload.requestid
                || response.ownerid !== payload.ownerid || !['learner', 'preview'].includes(response.mode)) {
            throw new Error('Unconfirmed lesson work');
        }
        if (response.workversion === null && response.cardhtml === null) {
            const url = this.workRefreshUrl(response.refreshurl);
            if (!url) {
                throw new Error('Invalid lesson work refresh');
            }
            this.failRead(url);
            return;
        }
        if (response.workversion !== payload.workversion + 1 || (response.stepid !== null && !isId(response.stepid))
                || !Array.isArray(response.actions) || !response.actions.every(action => workOperations.includes(action))) {
            throw new Error('Invalid lesson work version');
        }
        const frame = readWorkHtml(response.cardhtml, '[data-sl-work-response]');
        const card = this.readWorkCard(frame, owner, payload.page, payload.viewnonce);
        if (card.dataset.slWorkVersion !== String(response.workversion)) {
            throw new Error('Invalid lesson work card version');
        }
        const actions = workNodes(card, null, workAction).map(button => button.dataset.slWorkAction);
        const activeStep = workNodes(card, null, '[data-sl-active-work-step]')[0]?.dataset.slWorkStep ?? null;
        if (activeStep !== response.stepid || actions.length !== response.actions.length
                || response.actions.some(action => !actions.includes(action))) {
            throw new Error('Invalid lesson work actions');
        }
        const guards = {
            keep: readMap(frame.dataset.slKeepKeys, isKey),
            branch: readMap(frame.dataset.slBranchKeys, isKey),
            view: readMap(frame.dataset.slViewKeys, isKey),
        };
        const navigation = this.workNavigation(response.navigation);
        const statistics = readWorkHtml(response.statistics, this.statisticsSelector);
        const preferences = readPreferences(frame.dataset.slPlayerPreferences);
        this.replaceWork(request, card, guards, navigation, preferences);
        if (this.acceptsStatistics(request.statisticsScope)) {
            this.applyStatistics(statistics, request.statisticsScope.sequence);
        }
    }

    /** @param {object|null} navigation Подтверждённое обновление меню. @returns {object|null} */
    workNavigation(navigation) {
        if (navigation === null) {
            return null;
        }
        if (!navigation || navigation.basekey !== this.navKey
                || navigation.mode !== this.navigationMode || !isKey(navigation.key)) {
            throw new Error('Invalid lesson work navigation');
        }
        const contents = readWorkHtml(navigation.html, this.navSelector);
        const footer = document.createElement('template');
        footer.innerHTML = navigation.footer;
        if (typeof navigation.footer !== 'string' || footer.content.querySelector('script')) {
            throw new Error('Invalid lesson work footer');
        }
        return this.newNavigation(navigation.key, contents, footer.content);
    }

    /**
     * Сохраняет локальные черновики незатронутых шагов, владельцев и свободных панелей.
     *
     * @param {HTMLElement} owner Текущий общий владелец.
     * @param {HTMLElement|null} step Точечная область текущего шага.
     * @param {boolean} entire Сохранить только независимые вложенные работы.
     * @returns {object} Редактируемые поля и размещения вне изменённой области.
     */
    workNeighbors(owner, step, entire) {
        const outside = element => element.closest(workOwner) !== owner
            || (step ? element.closest(workStep) !== step : !entire && !activePath(element));
        const values = fields(owner).filter(outside).map(field => ({id: fieldAddress(field), value: fieldValue(field),
            dirty: this.dirty.has(field), nodeid: field.closest(widget)?.dataset.slNodeSource}));
        const ordering = [...owner.querySelectorAll('[data-sl-ordering-editable="true"]')]
            .filter(outside).flatMap(root => Ordering.capture(root));
        return {values, ordering};
    }

    /**
     * @param {HTMLElement} card Новая карточка.
     * @param {object} neighbors Совместимые локальные черновики.
     */
    restoreWorkNeighbors(card, neighbors) {
        const candidates = new Map(fields(card).map(field => [fieldAddress(field), field]));
        for (const draft of neighbors.values) {
            const {id, value, dirty, nodeid} = draft;
            const field = candidates.get(id);
            if (field && card.contains(field) && isEditable(field) && activePath(field)
                    && field.closest(widget)?.dataset.slNodeSource === nodeid) {
                if (!restoreField(field, value)) {
                    this.retainEditorDraft(field, value);
                    continue;
                }
                if (dirty && field.matches(textField)) {
                    this.dirty.add(field);
                }
            }
        }
        Ordering.restore(card, neighbors.ordering);
    }

    /** @param {HTMLElement} region Область сброшенной работы. */
    clearWorkMemory(region) {
        const owner = region.closest(workOwner);
        const assignment = owner?.dataset.slAssignmentId ?? '';
        const pass = owner?.dataset.slPassNo ?? '';
        const ids = new Set([...region.querySelectorAll('[id]')].map(fieldAddress));
        const prefixes = [...region.querySelectorAll(variant)].map(block => `${block.id}-panel-`);
        for (const [id, record] of this.memory) {
            if (record.assignment !== assignment || record.pass !== pass) {
                continue;
            }
            if (record.path.some(branch => prefixes.some(prefix => branch.startsWith(prefix)))) {
                this.memory.delete(id);
                continue;
            }
            ids.forEach(address => {
                record.values.delete(address);
                record.disclosures.delete(address);
            });
            record.ordering = record.ordering.filter(state => !ids.has(state.widgetId));
        }
    }

    /**
     * Обновляет только принятую карточку с расположенными внутри неё действиями.
     *
     * @param {object} request Принятая команда и её прежняя область.
     * @param {HTMLElement} current Проверенная новая оболочка.
     * @param {object} guards Свежие ключи проекции вариантов.
     * @param {object|null} navigation Согласованная навигация.
     * @param {object} preferences Эффективные флажки принятой карточки.
     */
    replaceWork(request, current, guards, navigation, preferences) {
        const {owner, step, payload} = request;
        const prior = new Set(workNodes(owner, null, answerKey).map(key => key.id));
        const before = workNodes(owner, null, '[data-sl-active-work-step]')[0]?.id;
        const neighbors = this.workNeighbors(owner, step, payload.operation === 'redo');
        if (['redo', 'redostep'].includes(payload.operation)) {
            this.clearWorkMemory(step ?? owner);
            this.workVariantDrafts.delete(this.workDraftKey(payload.ownerid, payload));
        }
        const paused = this.pause(owner);
        Media.dispose(owner);
        AnswerEditor.dispose(owner);
        replaceWorkCard(owner, current);
        this.promoteTabs(current);
        this.enableWork(current);
        this.restoreWorkNeighbors(current, neighbors);
        this.mountEditors(current);
        this.requestEditors(current);
        this.acceptPreferences(request.preferenceStamp, preferences, current);
        this.confirmWorkGuards(guards);
        const navFocus = navigation && this.replaceNavigation(navigation);
        if (navigation) {
            this.navKey = navigation.key;
            this.root.dataset.slNavKey = navigation.key;
            this.updateLinks();
        }
        if (current.dataset.slCompleted === 'true' && this.preferenceValues.hidecompleted) {
            current.dataset.slWorkKeepOpen = 'true';
        }
        const filterPaused = this.refreshFilter();
        this.reportWork(request, current, prior, before, navFocus, paused || filterPaused);
    }

    /** @param {object} guards Ключи управляемых областей из принятого снимка. */
    confirmWorkGuards(guards) {
        this.root.querySelectorAll(managed).forEach(block => {
            const id = block.dataset.slBlock;
            const viewkey = guards.view.get(id);
            if (guards.keep.has(id) && (block.dataset.slViewKey === (viewkey ?? ''))) {
                block.dataset.slKeepKey = guards.keep.get(id);
                block.dataset.slBranchKey = guards.branch.get(id) ?? '';
            }
        });
    }

    /**
     * Переводит фокус к новому действию или шагу и объявляет единый подтверждённый итог.
     *
     * @param {object} request Принятая команда.
     * @param {HTMLElement} card Действующая карточка.
     * @param {Set<string>} prior До этого доступные авторские ключи.
     * @param {string|undefined} before Прежний активный шаг.
     * @param {HTMLElement|null} navFocus Точка фокуса обновлённой навигации.
     * @param {boolean} paused Была фактическая автопауза.
     */
    reportWork(request, card, prior, before, navFocus, paused) {
        const active = workNodes(card, null, '[data-sl-active-work-step]')[0];
        const next = active && active.id !== before;
        const scope = request.step && document.getElementById(request.step.id);
        const result = workNodes(card, null, '[data-sl-work-result]')
            .find(element => (scope && element.closest(workStep) === scope) || (!scope && !element.closest(workStep)));
        const focus = next ? active.querySelector('[data-sl-title]') : workNodes(card, scope || null, workAction).find(isVisible);
        if (navFocus || !isVisible(document.activeElement) || document.activeElement === document.body) {
            this.focus(navFocus || focus || (isVisible(result) ? result : null) || card.querySelector('[data-sl-title]'));
        }
        const messages = [];
        if (['redo', 'redostep'].includes(request.payload.operation)) {
            messages.push(getString('playerworkreset', component));
        } else if (result) {
            messages.push(result.textContent.trim());
        } else if (!next) {
            messages.push(getString('playerworksaved', component));
        }
        if (next) {
            messages.push(getString('playerstepopened', component));
        }
        if (workNodes(card, null, answerKey).some(key => !prior.has(key.id))) {
            messages.push(getString('playeranswersavailable', component));
        }
        this.announceWithPause(Promise.all(messages).then(values => values.join(' ')), paused);
    }

    /** Подключает единственный блок настроек после проверки всех четырёх полей. */
    bindPreferences() {
        if (!this.settings || this.root.dataset.slCanPersistPreferences !== 'true') {
            return;
        }
        const controls = [...this.settings.querySelectorAll('input[type="checkbox"][data-sl-preference]')];
        if (controls.length !== preferenceFlags.length || controls.some((control, index) => {
            const flag = preferenceFlags[index];
            return control.dataset.slPreference !== flag || control.checked !== this.preferenceValues[flag];
        })) {
            return;
        }
        this.preferenceStatus = one(this.settings, '[data-sl-preference-status]');
        this.preferenceRetry = one(this.settings, '[data-sl-preference-retry]');
        if (!this.preferenceStatus || !this.preferenceRetry) {
            return;
        }
        this.preferencesController = new AbortController();
        const options = {signal: this.preferencesController.signal};
        controls.forEach((control, index) => {
            const flag = preferenceFlags[index];
            this.preferences.set(flag, {control, generation: 0, confirmed: 0, failed: false});
            control.disabled = false;
        });
        this.settings.addEventListener('change', event => this.changePreference(event.target), options);
        this.preferenceRetry.addEventListener('click', () => {
            const failed = [...this.preferences.values()].filter(state => state.failed);
            this.retryFocus = failed[0]?.control;
            failed.forEach(state => {
                state.failed = false;
            });
            this.savePreferences();
        }, options);
    }

    /** @param {HTMLElement} control Переключатель текущего урока. */
    changePreference(control) {
        const flag = control.dataset.slPreference;
        const state = this.preferences.get(flag);
        if (!this.live() || this.exited || state?.control !== control || this.preferenceValues[flag] === control.checked) {
            return;
        }
        state.generation++;
        state.failed = false;
        this.applyPreferences({...this.preferenceValues, [flag]: control.checked}, control);
        this.savePreferences();
    }

    /** @returns {boolean} В очереди ещё есть неподтверждённое намерение. */
    preferencesPending() {
        return [...this.preferences.values()].some(state => state.generation !== state.confirmed);
    }

    /** Записывает по одному последнему значению и учитывает новое намерение в ходе запроса. */
    async savePreferences() {
        if (this.writingPreference || !this.live() || this.exited) {
            return;
        }
        const next = [...this.preferences].find(([, state]) => state.generation !== state.confirmed && !state.failed);
        if (!next) {
            this.preferenceFeedback();
            this.finishNavigation();
            return;
        }
        const [flag, state] = next;
        const generation = state.generation;
        const cmid = this.cmid;
        const value = this.preferenceValues[flag] ? '1' : '0';
        this.writingPreference = true;
        this.preferenceFeedback();
        try {
            const [promise] = Ajax.call([{methodname: 'mod_smoothlingua_set_lesson_preference', args: {cmid, flag, value}}]);
            const result = await promise;
            if (result?.cmid !== cmid || result.flag !== flag || result.value !== value) {
                throw new Error('Unconfirmed lesson preference');
            }
            state.confirmed = generation;
            if (flag === 'subtitles' && state.generation === generation && this.live() && !this.exited) {
                this.setConfirmedSubtitles(result.value === '1');
            }
        } catch {
            state.failed = state.generation === generation;
        } finally {
            this.writingPreference = false;
            this.savePreferences();
        }
    }

    /** Обновляет статус очереди и возвращает фокус с исчезающей кнопки повтора. */
    preferenceFeedback() {
        const failed = [...this.preferences.values()].find(state => state.failed);
        const button = this.preferenceRetry;
        const status = this.preferenceStatus;
        if (!button || !status) {
            return;
        }
        if (!failed && button.contains(document.activeElement)) {
            this.focus(isVisible(this.retryFocus) ? this.retryFocus : this.heading);
        }
        button.hidden = !failed;
        const version = this.preferenceMessageVersion = (this.preferenceMessageVersion ?? 0) + 1;
        const key = failed ? 'preferencesavefailed' : (this.writingPreference ? 'preferencesaving' : '');
        const message = key ? getString(key, component) : Promise.resolve('');
        message.then(text => {
            if (this.live() && !this.exited && version === this.preferenceMessageVersion) {
                status.textContent = text;
            }
        }).catch(() => {});
    }

    /** @returns {object} Порядок чтения и поколения четырёх ключей на момент отправки. */
    preferenceStamp() {
        return {
            sequence: ++this.requestSequence,
            states: new Map([...this.preferences].map(([flag, state]) => [flag, {
                generation: state.generation, pending: state.generation !== state.confirmed,
            }])),
        };
    }

    /**
     * Применяет свежие значения чтения, сохраняя любые более новые локальные изменения.
     *
     * @param {object} stamp Поколения на момент отправки.
     * @param {object} server Флажки из допущённого ответа.
     * @param {HTMLElement} scope Вновь вставленная область.
     */
    acceptPreferences(stamp, server, scope) {
        const accepted = {...this.preferenceValues};
        preferenceFlags.forEach(flag => {
            const state = this.preferences.get(flag);
            const start = stamp.states.get(flag);
            const seen = this.preferenceSeen.get(flag) ?? 0;
            if (stamp.sequence > seen && (!state || (start && !start.pending && state.generation === state.confirmed
                    && state.generation === start.generation))) {
                this.preferenceSeen.set(flag, stamp.sequence);
                accepted[flag] = server[flag];
                if (flag === 'subtitles') {
                    this.setConfirmedSubtitles(server.subtitles);
                }
            }
        });
        this.applyPreferences(accepted);
        this.applyPresentation(scope, server, accepted);
    }

    /**
     * Обновляет только реально изменившуюся политику живого документа.
     *
     * @param {object} values Текущие значения флажков.
     * @param {HTMLElement|null} focus Пользовательский переключатель.
     */
    applyPreferences(values, focus = null) {
        const previous = this.preferenceValues;
        if (previous.autoexpand !== values.autoexpand) {
            this.disclosureVersions.card++;
        }
        if ((previous.autoexpand || previous.expandmedia) !== (values.autoexpand || values.expandmedia)) {
            this.disclosureVersions.media++;
        }
        this.preferenceValues = values;
        this.root.dataset.slPlayerPreferences = JSON.stringify(values);
        this.preferences.forEach((state, flag) => {
            state.control.checked = values[flag];
        });
        this.applyPresentation(this.scope, previous, values);
        if (previous.hidecompleted !== values.hidecompleted) {
            this.root.querySelectorAll('[data-sl-work-keep-open]').forEach(owner => delete owner.dataset.slWorkKeepOpen);
            if (this.refreshFilter(focus)) {
                this.say('playerplaybackpaused');
            }
        }
    }

    /**
     * Обновляет раскрытие только при изменении соответствующей политики.
     *
     * @param {HTMLElement} scope Допущённые ноды.
     * @param {object} previous Исходная политика этих нод.
     * @param {object} values Текущая политика.
     */
    applyPresentation(scope, previous, values) {
        const mediaOpen = values.autoexpand || values.expandmedia;
        const ordinaryChanged = values.autoexpand !== previous.autoexpand;
        const mediaChanged = mediaOpen !== (previous.autoexpand || previous.expandmedia);
        if (ordinaryChanged || mediaChanged) {
            scope.querySelectorAll('[data-sl-preference-disclosure]').forEach(toggle => {
                const media = toggle.dataset.slPreferenceDisclosure === 'media';
                if ((media && mediaChanged) || (!media && ordinaryChanged)) {
                    this.applyDisclosurePreference(toggle, media ? mediaOpen : values.autoexpand);
                }
            });
        }
    }

    /**
     * Сохраняет ручное раскрытие, если политика этого контрола не менялась.
     *
     * @param {HTMLElement} toggle Кнопка открываемой части.
     * @param {object} versions Поколения политики при сохранении черновика.
     * @returns {boolean}
     */
    canRestoreDisclosure(toggle, versions) {
        const kind = toggle.dataset.slPreferenceDisclosure;
        return !kind || versions[kind] === this.disclosureVersions[kind];
    }

    /**
     * Применяет только подтверждённое изменение режима дорожек ко всему уроку.
     *
     * @param {boolean} enabled Последнее применимое значение записи или чтения.
     */
    setConfirmedSubtitles(enabled) {
        if (enabled !== this.confirmedSubtitles) {
            this.confirmedSubtitles = enabled;
            Media.setSubtitles(this.root, enabled);
        }
    }

    /**
     * Обновляет раскрытие без объявления и без перемещения постороннего фокуса.
     *
     * @param {HTMLElement} toggle Кнопка раскрытия.
     * @param {boolean} expanded Действует настройка принудительного раскрытия.
     */
    applyDisclosurePreference(toggle, expanded) {
        const content = controlled(this.root, toggle);
        const open = expanded || toggle.hasAttribute('data-sl-open-by-default');
        if (!content || content.hidden === !open) {
            return;
        }
        if (!open) {
            if (content.contains(document.activeElement)) {
                this.focus(isVisible(toggle) ? toggle : this.heading);
            }
            this.pause(content);
        }
        content.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
    }

    /** @param {SubmitEvent} event Штатная отправка url_select. */
    submit(event) {
        const current = one(document, this.navSelector);
        if (event.defaultPrevented || this.navigationMode !== 'panel' || event.target.id !== this.goId
                || !current?.contains(event.target) || !this.preferencesPending() || this.resubmitting) {
            return;
        }
        const selected = one(event.target, 'select[name="jump"]')?.value;
        if (!selected) {
            return;
        }
        event.preventDefault();
        this.deferNavigation(() => {
            const live = one(document, this.navSelector);
            const form = live && one(live, `form[id="${this.goId}"]`);
            const select = form && one(form, 'select[name="jump"]');
            if (!select || ![...select.options].some(option => option.value === selected)) {
                return;
            }
            select.value = selected;
            this.resubmitting = true;
            try {
                form.requestSubmit(form.querySelector('[type="submit"]') ?? undefined);
            } finally {
                this.resubmitting = false;
            }
        });
    }

    /** @param {function(): void} navigate Последнее намерение обычного перехода. */
    deferNavigation(navigate) {
        this.navigation = navigate;
        this.finishNavigation();
    }

    /** Выпускает последнее намерение после подтверждения настроек. */
    finishNavigation() {
        if (this.navigation && !this.preferencesPending() && this.live() && !this.exited) {
            const navigate = this.navigation;
            this.navigation = null;
            navigate();
        }
    }

    /** @returns {object} Область и порядок чтения статистики. */
    statisticsScope() {
        return {sequence: ++this.requestSequence, nonce: this.viewnonce, branch: this.canonical.href};
    }

    /** @param {object} scope Область чтения. @returns {boolean} */
    acceptsStatistics(scope) {
        return this.live() && !this.exited && this.viewnonce === scope.nonce && this.canonical.href === scope.branch
            && scope.sequence > this.statisticsSequence;
    }

    /** Читает сводку после принятия внешнего результата или возврата к уроку. */
    refreshStatistics() {
        if (!this.live() || this.exited || !one(document, this.statisticsSelector)) {
            return;
        }
        const scope = this.statisticsScope();
        Fragment.loadFragment(component, 'lesson_statistics', this.root.dataset.slContextid, {})
            .done(html => {
                if (this.acceptsStatistics(scope)) {
                    try {
                        this.applyStatistics(readWorkHtml(html, this.statisticsSelector), scope.sequence);
                    } catch {
                        // Следующее допущённое чтение обновит сводку.
                    }
                }
            }).fail(error => {
                const denied = ['required_capability_exception', 'require_login_exception'].includes(error?.exception)
                    || ['accessdenied', 'nopermissions', 'requireloginerror', 'invalidcoursemodule'].includes(error?.errorcode);
                if (denied && this.acceptsStatistics(scope)) {
                    this.failRead();
                }
            });
    }

    /**
     * Обновляет тело нужного блока, сохраняя оболочку Moodle.
     *
     * @param {HTMLElement} statistics Допущённый блок сводки.
     * @param {number} sequence Порядок чтения.
     */
    applyStatistics(statistics, sequence) {
        const current = one(document, this.statisticsSelector);
        if (sequence > this.statisticsSequence && current) {
            const focused = current.contains(document.activeElement);
            current.replaceWith(statistics);
            this.statisticsSequence = sequence;
            if (focused) {
                this.focus(this.heading);
            }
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
        const assignment = link.dataset.slAssignmentId ?? '';
        if (![blockId, branch].every(isId) || assignment && !isId(assignment)
                || ![keepKey, this.navKey, this.page].every(isKey)) {
            this.failRead();
            return;
        }
        this.invalidateWork(block);
        this.navigation = null;
        const choices = decodeChoices(this.assignments);
        if (assignment) {
            choices.set(blockId, assignment);
        }
        const assignments = encodeChoices(choices);
        const request = {intent: ++this.intent, cmid: this.cmid, page: this.page, block: blockId,
            branch, assignment, assignments, keepKey, blockElement: block, link, viewnonce: this.viewnonce,
            navKey: this.navKey, navigationmode: this.navigationMode, preferenceStamp: this.preferenceStamp(),
            statisticsScope: this.statisticsScope()};
        this.request = request;
        this.focus(link);
        this.waiting(block);
        this.say('playervariantloading');
        Fragment.loadFragment(component, 'managed_variant', this.root.dataset.slContextid, {
            page: request.page, variant: encodeChoices(this.targetChoices(block, link)), block: blockId,
            branch, keepkey: keepKey, navkey: this.navKey, navigationmode: this.navigationMode,
            ...(this.viewnonce ? {viewnonce: this.viewnonce} : {}),
            ...(assignments ? {assignment: assignments} : {}),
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
            && request.viewnonce === this.viewnonce && request.navKey === this.navKey
            && request.blockElement.contains(request.link)
            && request.link.dataset.slBranch === request.branch
            && (request.link.dataset.slAssignmentId ?? '') === request.assignment;
    }

    /**
     * Применяет один ответ после проверки запроса и его конверта.
     *
     * @param {object} request Связанное намерение.
     * @param {string} html Разметка Fragment API.
     * @param {string} fragmentJavascript Служебные требования Core для проверяемого конверта.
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
     * Сверяет выбранную навигацию и нижние ссылки до изменения DOM.
     *
     * @param {string} key Ключ принятой проекции.
     * @param {HTMLElement|null} contents Новая навигация выбранного режима.
     * @param {DocumentFragment|HTMLElement|null} footer Новое тело нижней навигации.
     * @returns {object|null}
     */
    newNavigation(key, contents, footer) {
        if (key === this.navKey) {
            return null;
        }
        const current = one(document, this.navSelector);
        if (!contents?.matches(this.navSelector) || !footer || !this.footer?.isConnected
                || (!current && (this.navigationMode !== 'contents' || document.querySelector(this.navSelector)))) {
            throw new Error('Invalid lesson navigation');
        }
        if (footer.childElementCount > 1 || (footer.firstElementChild && !footer.firstElementChild.matches('nav'))) {
            throw new Error('Invalid lesson footer');
        }
        return {key, current, contents, footer};
    }

    /**
     * Сопоставляет фокус с прежней логической ссылкой или действием.
     *
     * @param {object} navigation Подтверждённые области навигации.
     * @returns {HTMLElement|null}
     */
    replaceNavigation(navigation) {
        const {current, contents, footer} = navigation;
        const active = document.activeElement;
        const oldArea = current?.contains(active) ? current : (this.footer.contains(active) ? this.footer : null);
        const nextArea = oldArea === this.footer ? this.footer : contents;
        const activeLink = active.closest('a[href]');
        const activeUrl = activeLink?.href;
        const activeRel = activeLink?.getAttribute('rel');
        const activePage = lessonUrl(activeUrl, this.view, this.cmid)?.searchParams.get('page');
        const oldForm = current?.querySelector('select');
        const pendingOption = oldForm?.selectedOptions[0]?.defaultSelected === false ? oldForm.value : null;
        current?.replaceWith(contents);
        const newForm = contents.querySelector('select');
        if (pendingOption !== null && newForm && [...newForm.options].some(option => option.value === pendingOption)) {
            newForm.value = pendingOption;
        }
        this.footer.replaceChildren(...footer.childNodes);
        if (!oldArea) {
            return null;
        }
        if (activeUrl) {
            return [...nextArea.querySelectorAll('a[href]')].find(link => {
                if (nextArea === this.footer) {
                    return link.href === activeUrl && link.getAttribute('rel') === activeRel;
                }
                return link.href === activeUrl
                    || (activePage && lessonUrl(link.href, this.view, this.cmid)?.searchParams.get('page') === activePage);
            }) ?? this.heading;
        }
        return nextArea.querySelector(active.type === 'submit' ? '[type="submit"]' : 'select') ?? this.heading;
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
        const navigation = this.newNavigation(response.navKey, response.navigation && one(response.navigation, this.navSelector),
            response.footer);
        const statistics = response.statistics && one(response.statistics, `:scope > ${this.statisticsSelector}`);
        if (response.statistics && (!statistics || response.statistics.childElementCount !== 1)) {
            throw new Error('Invalid lesson statistics fragment');
        }
        const active = document.activeElement;
        const common = this.sharedVariantNodes(scope);
        const oldFocus = scope.contains(active) && ![...common.values()].some(node => node.contains(active));
        const {paused} = this.pendingBlocks.get(block);
        const selected = response.outcome === 'selected';
        this.checkVariant(scope, request, response);
        this.remember(block, request, response);
        if (oldFocus) {
            this.focus(this.heading);
        }
        const replacementPaused = this.replaceVariantContent(scope, common, response);
        const selector = request.assignment ? assignmentLink : tab;
        const newLink = selected ? getOwned(block, selector).find(link => link.id === request.link.id) : null;
        block.dataset.slSelectedBranch = selected ? request.branch : '';
        block.dataset.slSelectedAssignment = selected ? response.assignment : '';
        block.dataset.slSelectedPass = newLink?.dataset.slPassNo ?? '';
        block.dataset.slBranchKey = response.branchKey ?? '';
        this.confirmReplacement(block, response);
        this.promoteTabs(block);
        this.enableWork(block);
        if (selected) {
            this.restoreBranch(block, request.branch);
        }
        this.mountEditors(scope);
        this.requestEditors(scope);
        this.acceptPreferences(request.preferenceStamp, response.preferences, scope);
        const navFocus = navigation ? this.replaceNavigation(navigation) : null;
        if (statistics) {
            this.applyStatistics(statistics, request.statisticsScope.sequence);
        }
        this.updateLinks();
        const filterPaused = this.refreshFilter();
        if (oldFocus || navFocus) {
            this.focus(navFocus ?? (active?.isConnected ? active : (newLink || this.blockFocus(block))));
        }
        window.history.replaceState(null, '', response.url.href);
        this.reportVariant(response, request, paused || replacementPaused || filterPaused, newLink);
    }

    /**
     * Заменяет панели и управление, сохраняя общий материал подключённым к документу.
     *
     * @param {HTMLElement} scope Пределы заменяемого блока.
     * @param {Map<string, HTMLElement>} common Неизменяемые узлы прежней версии.
     * @param {object} response Проверенная выдача.
     * @returns {boolean}
     */
    replaceVariantContent(scope, common, response) {
        const incoming = this.sharedVariantNodes(response.target);
        const currentItems = one(scope, ':scope > [data-sl-variant-items]');
        const nextItems = one(response.target, ':scope > [data-sl-variant-items]');
        if (!currentItems || !nextItems || JSON.stringify([...common.keys()]) !== JSON.stringify([...incoming.keys()])) {
            throw new Error('Invalid shared lesson material');
        }
        const anchors = new Map([...incoming].map(([key, element]) => [element, common.get(key)]));
        const changedPanels = this.replaceVariantChildren(currentItems, nextItems, anchors);
        anchors.set(nextItems, currentItems);
        const changedControls = this.replaceVariantChildren(scope, response.target, anchors);
        notifyFilterContentUpdated([scope]);
        return changedPanels || changedControls;
    }

    /**
     * Обновляет соседние диапазоны между подтверждёнными DOM-узлами.
     *
     * @param {HTMLElement} current Смонтированный контейнер.
     * @param {HTMLElement} replacement Инертная новая проекция.
     * @param {Map<HTMLElement, HTMLElement>} anchors Соответствие сохраняемых узлов.
     * @returns {boolean}
     */
    replaceVariantChildren(current, replacement, anchors) {
        const children = [...replacement.children];
        const retained = new Set(children.map(child => anchors.get(child)));
        let paused = false;
        [...current.children].filter(child => !retained.has(child)).forEach(child => {
            paused = this.pause(child) || paused;
            Media.dispose(child);
            AnswerEditor.dispose(child);
            Templates.replaceNode(child, '', '');
        });
        let next = null;
        children.reverse().forEach(child => {
            if (anchors.has(child)) {
                next = anchors.get(child);
            } else {
                current.insertBefore(child, next);
                next = child;
            }
        });
        return paused;
    }

    /**
     * Индексирует общий материал вне панели ветви.
     *
     * @param {HTMLElement} scope Контейнер блока.
     * @returns {Map<string, HTMLElement>}
     */
    sharedVariantNodes(scope) {
        const nodes = new Map();
        const body = scope.querySelector(':scope > [data-sl-variant-body]');
        if (body) {
            nodes.set('body', body);
        }
        const items = scope.querySelector(':scope > [data-sl-variant-items]');
        for (const node of items?.children ?? []) {
            if (!node.matches(panel) && node.id) {
                nodes.set(node.id, node);
            }
        }
        return nodes;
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
            const selector = request.assignment ? `${assignmentLink}[aria-current="true"]` : `${tab}[data-sl-selected="true"]`;
            const selected = [...response.target.querySelectorAll(selector)].find(link => !link.closest(variant));
            const correctAssignment = !request.assignment
                || selected?.dataset.slAssignmentId === request.assignment && isId(selected.dataset.slPassNo);
            if (!selected || selected.id !== request.link.id || selected.dataset.slBranch !== request.branch || !correctAssignment
                    || !panels.some(element => element.id === selected.getAttribute('aria-controls') && !element.hidden)
                    || response.url.hash !== `#${selected.id}`) {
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
        return getOwned(block, `${tab}[tabindex="0"], ${assignmentLink}, [data-sl-title]`).find(isVisible) ?? this.heading;
    }

    /**
     * @param {object} response Результат чтения.
     * @param {object} request Намерение выбора.
     * @param {boolean} paused Была фактическая автопауза.
     * @param {HTMLElement|null|undefined} link Вновь принятая вкладка.
     */
    reportVariant(response, request, paused, link) {
        if (link) {
            this.say('playerselected', controlTitle(link), paused);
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
        const ownTabs = [...response.target.querySelectorAll(`${tab}, ${assignmentLink}`)].filter(link => !link.closest(variant));
        const allowed = new Set(ownTabs.map(link => link.getAttribute('aria-controls')));
        const available = new Set(ownTabs.map(link => link.dataset.slAssignmentId ?? ''));
        const assignment = block.dataset.slSelectedAssignment ?? '';
        const denied = response.outcome === 'denied';
        const allowedPrevious = previous && allowed.has(previous.id) && available.has(assignment)
            && (!denied || request.assignment && assignment !== request.assignment);
        if (allowedPrevious && isKey(block.dataset.slBranchKey)) {
            this.captureBranch(block, previous);
        }
        if (denied && !request.assignment) {
            allowed.delete(previous?.id);
            allowed.delete(`${block.id}-panel-${request.branch}`);
        }
        for (const [id, record] of this.memory) {
            const branch = record.path.find(item => item.startsWith(`${block.id}-panel-`));
            const refused = denied && record.assignment === request.assignment;
            if (branch && (refused || !allowed.has(branch) || !available.has(record.assignment))) {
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
            const dirty = this.dirty.has(field);
            if (dirty || JSON.stringify(value) !== JSON.stringify(fieldValue(field, true))) {
                values.set(fieldAddress(field), {value, dirty});
            }
        }
        const disclosures = new Map([...previous.querySelectorAll(disclosureControls)].map(toggle => [
            toggle.getAttribute('aria-controls'), toggle.getAttribute('aria-expanded') === 'true',
        ]));
        const path = [];
        for (let element = previous; element; element = element.parentElement.closest(panel)) {
            path.push(element.id);
        }
        const assignment = block.dataset.slSelectedAssignment ?? '';
        const pass = block.dataset.slSelectedPass ?? '';
        this.memory.set(`${previous.id}:${assignment}:${pass}`, {path, assignment, pass, key: block.dataset.slBranchKey,
            values, disclosures, disclosureVersions: {...this.disclosureVersions}, ordering: Ordering.capture(previous)});
    }

    /**
     * @param {HTMLElement} block Блок с новым подтверждённым ключом выбранной ветви.
     * @param {string} branch Запрошенная ветвь.
     */
    restoreBranch(block, branch) {
        const id = `${block.id}-panel-${branch}`;
        const address = `${id}:${block.dataset.slSelectedAssignment ?? ''}:${block.dataset.slSelectedPass ?? ''}`;
        const previous = this.memory.get(address);
        if (!previous) {
            return;
        }
        this.memory.delete(address);
        if (block.dataset.slSelectedBranch !== branch || block.dataset.slBranchKey !== previous.key) {
            return;
        }
        const scope = getOwned(block, panel).find(element => element.id === id);
        for (const field of fields(scope)) {
            const valueRecord = previous.values.get(fieldAddress(field));
            if (valueRecord) {
                const {value, dirty} = valueRecord;
                if (!restoreField(field, value)) {
                    this.retainEditorDraft(field, value);
                    continue;
                }
                if (dirty && field.matches(textField)) {
                    this.dirty.add(field);
                }
            }
        }
        scope.querySelectorAll(disclosureControls).forEach(toggle => {
            const content = controlled(scope, toggle);
            if (content && previous.disclosures.has(content.id) && this.canRestoreDisclosure(toggle, previous.disclosureVersions)) {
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
            const {slSelectedBranch: branch, slSelectedAssignment: assignment = '', slSelectedPass: pass = ''} = ancestor.dataset;
            this.memory.delete(`${ancestor.id}-panel-${branch}:${assignment}:${pass}`);
        }
        this.root.querySelectorAll(managed).forEach(element => {
            element.dataset.slKeepKey = response.keepKeys.get(element.dataset.slBlock) ?? '';
            element.dataset.slViewKey = response.viewKeys.get(element.dataset.slBlock) ?? '';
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
        this.assignments = response.assignments;
        if (this.viewnonce !== response.viewnonce) {
            this.renewViewNonce(response.viewnonce);
        }
        this.navKey = response.navKey;
        this.root.dataset.slChoices = JSON.stringify(Object.fromEntries(response.choices));
        this.root.dataset.slAssignmentChoices = this.assignments;
        this.root.dataset.slNavKey = response.navKey;
        this.canonical = response.url;
        this.root.dataset.slCanonicalUrl = response.url.href;
    }

    /**
     * Переводит сохранённые формы и ссылки на локатор принятой проекции.
     *
     * @param {string} nonce Локатор из ответа проверенного фрагмента.
     */
    renewViewNonce(nonce) {
        const previous = this.viewnonce;
        this.viewnonce = nonce;
        this.root.dataset.slViewNonce = nonce;
        this.root.querySelectorAll('form[data-sl-material-view] input[name="viewnonce"]').forEach(input => {
            if (input.value === previous) {
                input.value = nonce;
            }
        });
        this.root.querySelectorAll('a[href*="viewnonce="]').forEach(link => {
            const url = new URL(link.href, this.view);
            if (url.origin === this.view.origin && url.searchParams.get('viewnonce') === previous) {
                url.searchParams.set('viewnonce', nonce);
                link.href = url.href;
            }
        });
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
        if (this.assignments) {
            url.searchParams.set('assignment', this.assignments);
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
            getOwned(block, assignmentLink).forEach(link => {
                const url = new URL(this.route(this.targetChoices(block, link), link.id));
                const assignments = decodeChoices(this.assignments);
                assignments.set(block.dataset.slBlock, link.dataset.slAssignmentId);
                url.searchParams.set('assignment', encodeChoices(assignments));
                link.href = url.href;
            });
        });
        const current = this.route(this.choices);
        const navigation = one(document, this.navSelector);
        const sidebar = navigation?.querySelector('a[aria-current="page"]');
        const option = navigation?.querySelector('option[selected]');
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
        this.canonical = url ?? this.view;
        if (url) {
            this.visit(url);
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
        this.workRetries.clear();
        this.workVariantReads.clear();
        this.workVariantDrafts.clear();
        this.workRequest = null;
        this.pendingBlocks.clear();
        this.request = null;
        this.navigation = null;
        this.pause(this.protected);
        this.protected.hidden = true;
        this.protected.inert = true;
        if (this.title) {
            this.title.hidden = true;
        }
        AnswerEditor.dispose(this.protected);
        this.preferencesController?.abort();
        [one(document, this.navSelector), one(document, this.statisticsSelector), this.settings].forEach(slot => {
            if (slot) {
                slot.hidden = true;
                slot.inert = true;
            }
        });
        this.status.textContent = '';
    }

    /** Защищает документ, даже если браузер сохраняет его как bfcache entry. */
    pagehide() {
        this.materialObserver.disconnect();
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
    if (!['contents', 'panel'].includes(root.dataset.slNavigationMode)) {
        return;
    }
    const lesson = new Lesson(root, view);
    lesson.bind();
    initialised.add(root);
};
