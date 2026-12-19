// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <https://www.gnu.org/licenses/>.

/**
 * Синхронизация поля свободного ответа со штатным редактором Moodle.
 *
 * @module     mod_smoothlingua/answer_editor
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const selector = 'textarea[data-sl-answer-editor]';
const states = new WeakMap();
const editEvents = 'input change undo redo';
let watchingTiny = false;
let getTinyInstance;

/**
 * Получает поля области, включая саму область при прямой передаче поля.
 *
 * @param {Element} scope Область плеера.
 * @returns {HTMLTextAreaElement[]} Поля ответа.
 */
const fields = scope => scope.matches?.(selector) ? [scope] : [...scope.querySelectorAll(selector)];

/**
 * Проверяет, что экземпляр принадлежит тому же установленному элементу.
 *
 * @param {HTMLTextAreaElement} field Установленное поле.
 * @param {object} state Состояние конкретного монтажа.
 * @returns {boolean}
 */
const active = (field, state) => field.isConnected && states.get(field) === state && !state.disposed;

/**
 * Откладывает освобождение до выхода из события TinyMCE.
 *
 * @param {HTMLTextAreaElement} field Исходное поле экземпляра.
 * @param {object} editor Экземпляр TinyMCE.
 */
const release = (field, editor) => {
    setTimeout(() => {
        const current = states.get(field);
        if ((!current || !active(field, current)) && !editor.removed && editor.getElement() === field) {
            editor.remove();
        }
    }, 0);
};

/**
 * Восстанавливает согласованное значение без пользовательского события ввода.
 *
 * @param {HTMLTextAreaElement} field Установленное поле.
 * @param {object} state Состояние конкретного монтажа.
 * @param {string} text Текст согласованного формата.
 */
const supply = (field, state, text) => {
    field.value = text;
    if (!state?.editor?.initialized || state.editor.removed) {
        if (state) {
            state.pending = text;
        }
        return;
    }
    state.updating = true;
    try {
        state.editor.setContent(text);
        state.editor.save();
    } finally {
        state.updating = false;
    }
};

/**
 * Привязывает уже готовый или создаваемый экземпляр к его элементу.
 *
 * @param {object} editor Экземпляр для нового либо уже созданного поля.
 */
const bind = editor => {
    const field = editor.getElement();
    const state = states.get(field);
    if (!state || state.editor === editor) {
        return;
    }
    state.editor = editor;
    const ready = () => {
        if (!active(field, state)) {
            release(field, editor);
            return;
        }
        if (state.pending !== undefined) {
            const text = state.pending;
            state.pending = undefined;
            supply(field, state, text);
        }
        editor.on(editEvents, state.notify);
    };
    if (editor.initialized) {
        ready();
    } else {
        editor.once('init', ready);
    }
};

/**
 * Подписывается на создание TinyMCE, сохраняя нативную работу при сбое загрузчика.
 */
const watchTiny = () => {
    if (watchingTiny) {
        return;
    }
    watchingTiny = true;
    Promise.all([import('editor_tiny/editor'), import('editor_tiny/loader')])
        .then(([editor, loader]) => {
            getTinyInstance = editor.getInstanceForElement;
            return loader.getTinyMCE();
        })
        .then(manager => {
            manager.on('AddEditor', event => bind(event.editor));
            manager.get().forEach(bind);
            return manager;
        })
        .catch(() => {
            watchingTiny = false;
        });
};

/**
 * Подключает ввод для установленных полей области.
 *
 * @param {Element} scope Установленная область плеера.
 * @param {function(HTMLTextAreaElement):void} oninput Уведомление о пользовательском изменении.
 */
export const mount = (scope, oninput) => {
    for (const field of fields(scope)) {
        const mounted = states.get(field);
        if (mounted && !mounted.disposed) {
            mounted.oninput = oninput;
            continue;
        }
        const state = {oninput, disposed: false, updating: false};
        state.notify = () => {
            if (active(field, state) && !state.updating) {
                if (!state.editor?.initialized) {
                    state.pending = field.value;
                }
                state.oninput(field);
            }
        };
        states.set(field, state);
        field.addEventListener('input', state.notify);
        if (field.dataset.slAnswerEditor === 'tiny') {
            watchTiny();
            const editor = getTinyInstance?.(field);
            if (editor) {
                bind(editor);
            }
        }
    }
};

/**
 * Считывает актуальную пару даже при фокусе внутри TinyMCE.
 *
 * @param {HTMLTextAreaElement} field Поле ответа.
 * @returns {{textvalue: string, textformat: number}} Текущая пара.
 */
export const read = field => {
    const state = states.get(field);
    const editor = state?.editor ?? getTinyInstance?.(field);
    let text = field.value;
    if (editor?.initialized && !editor.removed && editor.getElement() === field) {
        text = editor.getContent();
        editor.save();
    }
    return {textvalue: text, textformat: Number(field.dataset.slTextFormat)};
};

/**
 * Подставляет совместимую пару, включая явную пустоту.
 *
 * @param {HTMLTextAreaElement} field Поле ответа.
 * @param {{textvalue: string, textformat: number}} value Сохранённый черновик области.
 * @returns {boolean} Выполнена ли подстановка.
 */
export const restore = (field, value) => {
    if (typeof value?.textvalue !== 'string' || !Number.isInteger(value.textformat)
            || value.textformat !== Number(field.dataset.slTextFormat)) {
        return false;
    }
    supply(field, states.get(field), value.textvalue);
    return true;
};

/**
 * Освобождает удаляемую область и помечает асинхронно создаваемые экземпляры.
 *
 * @param {Element} scope Удаляемая область плеера.
 */
export const dispose = scope => {
    for (const field of fields(scope)) {
        const state = states.get(field);
        if (!state || state.disposed) {
            continue;
        }
        state.disposed = true;
        field.removeEventListener('input', state.notify);
        if (state.editor?.initialized) {
            state.editor.off(editEvents, state.notify);
            release(field, state.editor);
        }
    }
};
