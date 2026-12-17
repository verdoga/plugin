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
 * Опрашивает историю речевого чата и выполняет подтверждённые браузерные команды.
 *
 * @module mod_smoothlingua/speaking
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {get_strings as getStrings} from 'core/str';
import SpeakingHistory from './speaking_history';
import SpeakingRecorder from './speaking_recorder';

const component = 'mod_smoothlingua';
const chatActions = ['send', 'done', 'redo', 'swap'];
const strings = [
    'assignmentaccessdenied', 'speakinginvalidmessage', 'speakingmicrophonecapture', 'speakingmicrophonemissing',
    'speakingmicrophonepermission', 'speakingnetwork', 'speakingnewmessage', 'speakingpreview', 'speakingrecordfailed',
    'speakingrecording', 'speakingrecordunsupported', 'speakingrolesupdated', 'speakingvoiceoversize',
];
const pollInterval = 5000;
const presenceInterval = 15000;

/**
 * Выполняет запрос без использования общей страницы в качестве JSON.
 *
 * @param {URL} url Ссылка чата, сформированная сервером.
 * @param {FormData|null} body Поля POST или null для GET.
 * @returns {Promise<Object>} Ответ HTTP и проверенная структура JSON.
 */
const request = async(url, body = null) => {
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 20000);
    try {
        const response = await fetch(url, {
            method: body === null ? 'GET' : 'POST',
            body,
            credentials: 'same-origin',
            cache: 'no-store',
            signal: controller.signal,
        });
        if (response.status === 204 || response.status === 403 || response.status === 401 || response.redirected) {
            return {status: response.redirected ? 403 : response.status, data: null};
        }
        if (!response.headers.get('Content-Type')?.includes('application/json')) {
            throw new Error('Invalid speaking response type');
        }
        return {status: response.status, data: await response.json()};
    } finally {
        window.clearTimeout(timeout);
    }
};

/**
 * Проверяет идентичность ответа, включая первое назначение канонического ID.
 *
 * @param {string} previous Текущий адрес вкладки.
 * @param {string} next Адрес сервера для того же контекста.
 * @returns {boolean} Допустимый переход URL.
 */
const sameChat = (previous, next) => {
    const current = new URL(previous);
    const fresh = new URL(next);
    return current.origin === fresh.origin && current.pathname === fresh.pathname
        && ['cmid', 'nodeid', 'assignmentid'].every(key => current.searchParams.get(key) === fresh.searchParams.get(key))
        && (!current.searchParams.has('chatid') || current.searchParams.get('chatid') === fresh.searchParams.get('chatid'));
};

/**
 * Получает новый ключ действия.
 *
 * @returns {string} Шестнадцатеричный ключ команды.
 */
const operation = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), byte =>
    byte.toString(16).padStart(2, '0')).join('');

/** Сохраняет черновик, курсоры и состояние применённых ответов одной вкладки. */
class SpeakingChat {
    /**
     * @param {HTMLElement} root Контейнер речевого чата.
     * @param {Object} state Первоначальное состояние.
     * @param {Object} options Курсоры и размер аудиозагрузки.
     * @param {Object} labels Локализованные сообщения.
     */
    constructor(root, state, options, labels) {
        this.root = root;
        this.state = state;
        this.reviewHtml = this.element('review').innerHTML;
        this.labels = labels;
        this.canonical = root.dataset.speakingUrl;
        this.status = this.element('status');
        this.errors = this.element('errors');
        this.retry = this.element('retry');
        this.sound = this.element('sound');
        this.work = this.element('work');
        this.forms = Object.fromEntries(chatActions.map(name => [name, root.querySelector('[data-speaking-form="' + name + '"]')]));
        this.input = this.forms.send.elements.message;
        this.history = new SpeakingHistory(this.element('history'), this.element('earlier'), this.element('jump'), options);
        this.recorder = new SpeakingRecorder(this.forms.send, options.maxbytes, key => this.announce(key),
            key => this.report(this.labels[key] ?? ''), recording => {
                if (this.retryAction?.recording === recording) {
                    this.forgetRetry();
                }
            });
        this.queue = Promise.resolve();
        this.closed = false;
        this.polling = false;
        this.presenting = false;
        this.sending = false;
        this.audio = null;
        this.copyUrl = null;
        this.retryAction = null;
    }

    /**
     * Выбирает один элемент в контейнере чата.
     *
     * @param {string} name Суффикс атрибута.
     * @returns {HTMLElement} Элемент интерфейса.
     */
    element(name) {
        return this.root.querySelector('[data-speaking-' + name + ']');
    }

    /** Подключает событийные действия и начинает чтение. */
    open() {
        for (const [action, form] of Object.entries(this.forms)) {
            form.addEventListener('submit', event => {
                event.preventDefault();
                this.submit(action, form);
            });
        }
        this.retry.addEventListener('click', () => this.send(this.retryAction));
        this.history.earlier.addEventListener('click', event => {
            if (!event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
                event.preventDefault();
                this.enqueue(() => this.refresh('before'));
            }
        });
        this.sound.addEventListener('click', () => this.toggleSound());
        ['focus', 'online', 'pageshow'].forEach(event => window.addEventListener(event, () => this.resume()));
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) {
                this.resume();
            }
        });
        window.addEventListener('pagehide', () => {
            this.recorder.reset();
            this.clearCopyAudio();
            this.sound.setAttribute('aria-pressed', 'false');
            this.audio?.close().catch(() => {});
            this.audio = null;
        });
        this.presenceTimer = window.setInterval(() => this.present(), presenceInterval);
        this.sound.hidden = !this.state.present;
        this.resume();
    }

    /**
     * Выполняет одно чтение или действие после предыдущего ответа.
     *
     * @param {Function} task Операция с изменением видимого состояния.
     * @returns {Promise} Завершение операции.
     */
    enqueue(task) {
        const execution = this.queue.then(() => this.closed ? undefined : task());
        this.queue = execution.catch(() => this.report(this.labels.speakingnetwork, 'network'));
        return this.queue;
    }

    /** Возобновляет чтение и присутствие после возврата во вкладку или сеть. */
    resume() {
        this.poll();
        this.present();
    }

    /** Последовательно опрашивает новые порции. */
    poll() {
        if (this.closed || this.polling) {
            return;
        }
        window.clearTimeout(this.pollTimer);
        this.polling = true;
        this.enqueue(() => this.refresh('after')).finally(() => {
            this.polling = false;
            if (!this.closed) {
                this.pollTimer = window.setTimeout(() => this.poll(), pollInterval);
            }
        });
    }

    /**
     * Формирует адрес запроса с курсором указанного направления.
     *
     * @param {string} canonical Канонический адрес.
     * @param {string|null} direction Имя курсора для истории.
     * @returns {URL} Адрес приватного JSON-ответа.
     */
    endpoint(canonical, direction = null) {
        const url = new URL(canonical);
        url.searchParams.set('format', 'json');
        if (direction !== null) {
            url.searchParams.set(direction, this.history[direction]);
        }
        return url;
    }

    /**
     * Читает одно направление, продолжая вперёд после заполненной порции.
     *
     * @param {string} direction after или before.
     */
    async refresh(direction) {
        if (direction === 'before' && !this.history.canGoBack) {
            return;
        }
        let more;
        do {
            const requested = this.canonical;
            const cursor = this.history[direction];
            const {status, data} = await request(this.endpoint(requested, direction));
            if (status === 403 || status === 401) {
                this.deny();
                return;
            }
            const messages = status === 200 ? this.apply(data, requested, direction) : null;
            if (messages === null) {
                this.report(this.labels.speakingnetwork, 'network');
                return;
            }
            if (direction === 'after') {
                this.announceIncoming(messages);
            }
            more = direction === 'after' && data.history.hasmore && this.history.after > cursor;
        } while (more);
    }

    /** Отмечает присутствие в текущем совместном контексте. */
    async present() {
        if (this.closed || !this.state.present || this.presenting) {
            return;
        }
        this.presenting = true;
        const body = new FormData();
        body.set('sesskey', this.forms.send.elements.sesskey.value);
        body.set('speakingaction', 'present');
        try {
            const response = await request(this.endpoint(this.canonical), body);
            if (response.status === 403 || response.status === 401) {
                this.poll();
            }
        } catch {
            // Чтение и следующая отметка используют собственный повтор.
        } finally {
            this.presenting = false;
        }
    }

    /**
     * Применяет только свежую разрешённую порцию того же чата.
     *
     * @param {Object} data Формат ответа интерфейса.
     * @param {string} requested Адрес, с которым ушёл запрос.
     * @param {string} direction Направление порции.
     * @returns {Array|null} Вставленные сообщения, null для неприменимого ответа.
     */
    apply(data, requested, direction) {
        if (!data?.chaturl || !data.state || !Array.isArray(data.history?.messages)
                || !sameChat(requested, data.chaturl) || !sameChat(this.canonical, data.chaturl)) {
            return null;
        }
        const active = document.activeElement;
        const focusInChat = this.root.contains(active);
        const previous = this.state;
        const anchor = direction === 'before' ? this.history.anchor() : null;
        const anchorTop = anchor?.getBoundingClientRect().top;
        if (this.canonical !== data.chaturl) {
            this.canonical = data.chaturl;
            window.history.replaceState(window.history.state, '', this.canonical);
        }
        this.work.href = data.workurl;
        this.syncControls(data.state);
        this.syncReview(data.reviewhtml);
        this.history.restrict(data.state.through);
        const messages = this.history.merge(data.history, direction);
        this.history.updateLink(this.canonical);
        if (previous.submission !== data.state.submission && data.state.submission) {
            this.announceText(data.state.submission);
        } else if (previous.swapstatus !== data.state.swapstatus && data.state.swapstatus) {
            this.announceText(data.state.swapstatus);
        }
        if (this.errors.dataset.source === 'network') {
            this.report('');
        }
        if (focusInChat && (!active.isConnected || active.closest('[hidden]'))) {
            this.status.focus({preventScroll: true});
        }
        if (anchor?.isConnected) {
            window.scrollBy({top: anchor.getBoundingClientRect().top - anchorTop, behavior: 'instant'});
        }
        return messages;
    }

    /**
     * Синхронизирует видимые действия и переносит устаревший черновик отдельно.
     *
     * @param {Object} state Новое состояние страницы.
     */
    syncControls(state) {
        if (this.state.send && (!state.send || this.state.passno !== state.passno)) {
            this.preserveDraft();
        }
        this.state = state;
        for (const field of this.root.querySelectorAll('[data-speaking-state]')) {
            const value = state[field.dataset.speakingState];
            if (field.textContent !== value) {
                field.textContent = value;
            }
            field.hidden = !value;
        }
        for (const [action, form] of Object.entries(this.forms)) {
            form.hidden = !state[action];
            form.action = this.canonical;
            for (const name of ['passno', 'workid', 'acceptedid', 'confirmversion']) {
                if (form.elements[name]) {
                    form.elements[name].value = state[name];
                }
            }
        }
        this.sound.hidden = !state.present;
    }

    /**
     * Обновляет результаты из общего серверного шаблона без замены неизменившихся ссылок.
     *
     * @param {String} html Экранированная разметка результата проверки.
     */
    syncReview(html) {
        const target = this.element('review');
        if (typeof html === 'string' && this.reviewHtml !== html) {
            target.innerHTML = html;
            this.reviewHtml = html;
        }
    }

    /** Оставляет устаревший черновик доступным для копирования и прослушивания. */
    preserveDraft() {
        const text = this.input.value;
        const recording = this.recorder.recording;
        this.input.value = '';
        this.recorder.reset();
        if (text === '' && recording === null) {
            return;
        }
        this.element('copy-area').hidden = false;
        this.root.querySelector('#speaking-draft').value = text;
        this.clearCopyAudio();
        if (recording !== null) {
            const audio = this.element('copy-audio');
            this.copyUrl = URL.createObjectURL(recording.blob);
            audio.src = this.copyUrl;
            audio.hidden = false;
        }
    }

    /** Освобождает URL локальной копии аудио. */
    clearCopyAudio() {
        if (this.copyUrl !== null) {
            const audio = this.element('copy-audio');
            audio.removeAttribute('src');
            audio.load();
            audio.hidden = true;
            URL.revokeObjectURL(this.copyUrl);
            this.copyUrl = null;
        }
    }

    /**
     * Снимок формы сохраняет исходный проход и операцию для повтора.
     *
     * @param {string} action Действие кнопки.
     * @param {HTMLFormElement} form Исходная форма Moodle.
     */
    submit(action, form) {
        if (this.closed || this.sending || form.hidden || (action === 'send' && this.recorder.busy)) {
            return;
        }
        const body = new FormData(form);
        const text = action === 'send' ? this.input.value : null;
        const recording = action === 'send' ? this.recorder.recording : null;
        if (action === 'send' && ((text.trim() === '') === (recording === null))) {
            this.report(this.labels.speakinginvalidmessage);
            return;
        }
        const stateFields = ['passno', 'workid', 'acceptedid', 'confirmversion'].map(name => body.get(name));
        const key = JSON.stringify([action, ...stateFields, text]);
        const previous = this.retryAction;
        if (previous?.key === key && previous.recording === recording) {
            this.send(previous);
            return;
        }
        if (recording !== null) {
            body.delete('message');
            body.append('recording', recording.blob, recording.filename);
        }
        if (body.has('operation')) {
            body.set('operation', operation());
        }
        this.send({action, key, text, recording, body, url: this.canonical});
    }

    /**
     * Проверяет, осталась ли голосовая запись команды в текущем черновике.
     *
     * @param {Object} command Подготовленная команда.
     * @returns {boolean} Команда без аудио или с актуальной записью.
     */
    matchesRecording(command) {
        return command.recording === null || command.recording === this.recorder.recording;
    }

    /**
     * Отправляет неизменяемый снимок команды и сохраняет его до подтверждения.
     *
     * @param {Object|null} command Подготовленная команда.
     */
    send(command) {
        if (this.closed || this.sending || command === null || !this.matchesRecording(command)) {
            return;
        }
        this.sending = true;
        this.report('');
        this.enqueue(() => this.perform(command)).finally(() => {
            this.sending = false;
        });
    }

    /**
     * Обрабатывает подтверждение, устаревание или обратимый сбой.
     *
     * @param {Object} command Подготовленная команда.
     */
    async perform(command) {
        if (!this.matchesRecording(command)) {
            return;
        }
        let result;
        try {
            result = await request(this.endpoint(command.url, 'after'), command.body);
        } catch {
            this.offerRetry(command, this.labels.speakingnetwork);
            return;
        }

        const {status, data} = result;
        if (status === 403 || status === 401) {
            this.deny();
            return;
        }
        const stale = status === 409 && data?.status === 'stale';
        const accepted = status === 200 && ['applied', 'replayed'].includes(data?.status);
        if (!stale && !accepted) {
            this.offerRetry(command, data?.error ?? this.labels.speakingnetwork, status !== 400 || command.recording === null);
            return;
        }

        this.forgetRetry();
        if (accepted && command.action === 'send' && command.body.get('passno') === String(this.state.passno)) {
            if (this.input.value === command.text) {
                this.input.value = '';
            }
            if (this.recorder.recording === command.recording && command.recording !== null) {
                this.recorder.reset();
            }
        }
        if (stale && data.chaturl === null && data.workurl) {
            this.deny(data.notice, data.workurl);
            return;
        }
        const messages = this.apply(data, command.url, 'after');
        if (messages === null) {
            this.offerRetry(command, this.labels.speakingnetwork);
            return;
        }
        if (stale) {
            this.report(data.notice);
            this.announceIncoming(messages);
        } else {
            this.announceIncoming(messages, data.notice);
        }
        this.poll();
    }

    /**
     * Показывает сбой актуальной команды и сохраняет операцию при возможности повтора.
     *
     * @param {Object} command Сохранённая команда.
     * @param {string} message Локализованная причина.
     * @param {boolean} retryable Допускает ли результат повтор той же команды.
     */
    offerRetry(command, message, retryable = true) {
        if (!this.matchesRecording(command)) {
            return;
        }
        this.report(message);
        if (!retryable) {
            this.forgetRetry();
            return;
        }
        this.retryAction = command;
        this.retry.hidden = false;
    }

    /** Завершает повтор после определённого результата сервера. */
    forgetRetry() {
        this.retryAction = null;
        if (this.retry === document.activeElement) {
            this.status.focus({preventScroll: true});
        }
        this.retry.hidden = true;
    }

    /**
     * Прекращает живую работу и убирает историю при утрате разрешения.
     *
     * @param {string} message Локализованная причина.
     * @param {string|null} workurl Проверенный адрес, если сервер его вернул.
     */
    deny(message = this.labels.assignmentaccessdenied, workurl = null) {
        this.closed = true;
        window.clearInterval(this.presenceTimer);
        window.clearTimeout(this.pollTimer);
        this.preserveDraft();
        this.history.clear();
        this.syncReview('');
        this.forgetRetry();
        this.root.querySelector('[data-speaking-context-area]').hidden = true;
        this.sound.hidden = true;
        this.work.hidden = workurl === null;
        if (workurl !== null) {
            this.work.href = workurl;
        }
        Object.values(this.forms).forEach(form => {
            form.hidden = true;
        });
        const earlierPage = this.element('current-page');
        if (earlierPage) {
            earlierPage.hidden = true;
        }
        this.status.textContent = '';
        this.report(message);
        this.errors.focus({preventScroll: true});
    }

    /**
     * Объявляет новые записи и при разрешении один раз подаёт короткий сигнал.
     *
     * @param {Array} messages Впервые добавленные сообщения.
     * @param {string|null} notice Подтверждение собственного действия, если было.
     */
    announceIncoming(messages, notice = null) {
        const details = notice === null ? [] : [notice];
        if (messages.some(message => message.kind === 'system')) {
            details.push(this.labels.speakingrolesupdated);
        }
        const otherMessage = messages.some(message => !message.own && message.kind !== 'system');
        if (otherMessage || (notice === null && messages.some(message => message.kind !== 'system'))) {
            details.push(this.labels.speakingnewmessage);
        }
        if (details.length) {
            this.announceText(details.join(' '));
        }
        if (otherMessage) {
            this.beep();
        }
    }

    /** Запрашивает разблокирование звука только по кнопке. */
    async toggleSound() {
        if (this.sound.getAttribute('aria-pressed') === 'true') {
            this.sound.setAttribute('aria-pressed', 'false');
            return;
        }
        try {
            this.audio ??= new AudioContext();
            await this.audio.resume();
            this.sound.setAttribute('aria-pressed', this.audio.state === 'running' ? 'true' : 'false');
        } catch {
            this.sound.setAttribute('aria-pressed', 'false');
        }
    }

    /** Воспроизводит короткий сигнал без данных голосового сообщения. */
    beep() {
        if (this.sound.hidden || this.sound.getAttribute('aria-pressed') !== 'true' || this.audio?.state !== 'running') {
            return;
        }
        const start = this.audio.currentTime;
        const tone = this.audio.createOscillator();
        const volume = this.audio.createGain();
        tone.frequency.value = 550;
        volume.gain.setValueAtTime(0.04, start);
        volume.gain.exponentialRampToValueAtTime(0.001, start + 0.15);
        tone.connect(volume);
        volume.connect(this.audio.destination);
        tone.start(start);
        tone.stop(start + 0.15);
    }

    /**
     * Объявляет локализованный статус.
     *
     * @param {string} key Языковой ключ.
     */
    announce(key) {
        this.announceText(this.labels[key]);
    }

    /**
     * Объявляет подтверждение или изменение в существующем регионе.
     *
     * @param {string} text Локализованное сообщение.
     */
    announceText(text) {
        this.status.replaceChildren(document.createTextNode(text));
    }

    /**
     * Объявляет и показывает ошибку как обычный текст.
     *
     * @param {string} message Локализованная причина.
     * @param {string} source Источник ошибки для восстановления после сети.
     */
    report(message, source = '') {
        this.errors.dataset.source = source;
        if (this.errors.textContent !== message) {
            this.errors.textContent = message;
        }
    }
}

/**
 * Подключает улучшения к полной Moodle-странице речевой практики.
 *
 * @param {Object} state Первоначальное состояние.
 * @param {Object} options Курсоры и предел записи.
 */
export const init = async(state, options) => {
    const root = document.querySelector('[data-speaking-chat]');
    if (!root) {
        return;
    }
    const values = await getStrings(strings.map(key => ({key, component})));
    const labels = Object.fromEntries(strings.map((key, index) => [key, values[index]]));
    new SpeakingChat(root, state, options, labels).open();
};
