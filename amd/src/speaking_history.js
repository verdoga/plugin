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
 * Два направления чтения переписки с локальными заголовками дней.
 *
 * @module mod_smoothlingua/speaking_history
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/** Поддерживает порядок сообщений и положение чтения в существующем DOM. */
export default class SpeakingHistory {
    /**
     * @param {HTMLElement} section Область сообщений.
     * @param {HTMLElement} earlier Ссылка на старую историю.
     * @param {HTMLElement} jump Кнопка перехода к последней записи.
     * @param {Object} cursors Начальные курсоры.
     */
    constructor(section, earlier, jump, cursors) {
        this.section = section;
        this.earlier = earlier;
        this.jump = jump;
        this.empty = section.querySelector('[data-speaking-empty]');
        this.after = cursors.after;
        this.before = cursors.before;
        this.days = new Map(Array.from(section.querySelectorAll('[data-speaking-day]'), day => [day.dataset.speakingDay, day]));
        this.messages = new Map(Array.from(section.querySelectorAll('[data-speaking-message]'),
            message => [Number(message.dataset.speakingMessage), message]));
        this.canGoBack = !earlier.hidden;
        this.latest = null;
        this.jump.addEventListener('click', () => {
            if (this.latest?.isConnected) {
                this.latest.focus();
                this.latest.scrollIntoView({block: 'nearest'});
            }
            this.jump.hidden = true;
        });
    }

    /**
     * Удаляет сообщения, которые стали выходить за разрешённую границу.
     *
     * @param {number|null} through Допустимый верхний ID.
     */
    restrict(through) {
        if (through === null) {
            return;
        }
        for (const [id, message] of this.messages) {
            if (id > through) {
                message.remove();
                this.messages.delete(id);
            }
        }
        this.days.forEach((day, key) => {
            if (!day.querySelector('[data-speaking-message]')) {
                day.remove();
                this.days.delete(key);
            }
        });
        this.after = Math.min(through, this.after);
        if (this.before !== null && !this.messages.has(this.before)) {
            this.before = null;
            this.canGoBack = false;
        }
        if (this.latest !== null && !this.latest.isConnected) {
            this.latest = null;
            this.jump.hidden = true;
        }
        this.empty.hidden = this.messages.size > 0;
    }

    /** Убирает историю при утрате допуска. */
    clear() {
        this.restrict(0);
        this.canGoBack = false;
        this.earlier.hidden = true;
        this.jump.hidden = true;
        this.section.hidden = true;
    }

    /**
     * Вставляет порцию истории в порядке сохранения.
     *
     * @param {Object} page Порция сервера.
     * @param {string} direction after или before.
     * @returns {Array} Впервые вставленные сообщения.
     */
    merge(page, direction) {
        const inserted = page.messages.filter(message => this.insert(message));
        if (direction === 'before') {
            this.before = page.oldest ?? this.before;
            this.canGoBack = page.hasmore;
        } else {
            for (const message of inserted) {
                this.after = Math.max(this.after, message.id);
            }
            if (this.before === null && inserted.length) {
                this.before = inserted[0].id;
            }
            if (inserted.length > 0) {
                this.latest = this.messages.get(this.after);
                const bounds = this.latest.getBoundingClientRect();
                this.jump.hidden = bounds.top >= 0 && bounds.bottom <= window.innerHeight;
            }
        }
        this.empty.hidden = this.messages.size > 0;
        return inserted;
    }

    /**
     * Обновляет обычную ссылку на старую порцию.
     *
     * @param {string} canonical Канонический адрес чата.
     */
    updateLink(canonical) {
        this.earlier.hidden = !this.canGoBack || this.before === null;
        if (!this.earlier.hidden) {
            const url = new URL(canonical);
            url.searchParams.set('before', this.before);
            this.earlier.href = url;
        }
    }

    /**
     * Находит видимую запись для сохранения положения при подгрузке.
     *
     * @returns {HTMLElement|undefined} Опорный элемент.
     */
    anchor() {
        return Array.from(this.section.querySelectorAll('[data-speaking-message]')).find(message => {
            const bounds = message.getBoundingClientRect();
            return bounds.bottom > 0 && bounds.top < window.innerHeight;
        });
    }

    /**
     * Добавляет новый ID в его календарный день.
     *
     * @param {Object} message Поля браузерного представления.
     * @returns {boolean} Запись добавлена.
     */
    insert(message) {
        if (this.messages.has(message.id)) {
            return false;
        }
        const template = document.createElement('template');
        template.innerHTML = message.html.trim();
        const article = template.content.firstElementChild;
        if (!article?.matches('[data-speaking-message]') || Number(article.dataset.speakingMessage) !== message.id) {
            throw new Error('Invalid speaking message');
        }
        const day = this.day(message.day, message.daylabel);
        const next = Array.from(day.children).find(node => Number(node.dataset.speakingMessage) > message.id);
        day.insertBefore(article, next ?? null);
        this.messages.set(message.id, article);
        return true;
    }

    /**
     * Возвращает или создаёт единственный заголовок локального дня.
     *
     * @param {string} key Стабильный ключ дня.
     * @param {string} label Локализованная дата.
     * @returns {HTMLElement} Контейнер дня.
     */
    day(key, label) {
        if (this.days.has(key)) {
            return this.days.get(key);
        }
        const day = document.createElement('div');
        day.className = 'mb-3';
        day.dataset.speakingDay = key;
        const heading = document.createElement('h2');
        heading.className = 'h5';
        heading.textContent = label;
        day.append(heading);
        const next = Array.from(this.days.values())
            .filter(node => node.dataset.speakingDay > key)
            .sort((a, b) => a.dataset.speakingDay.localeCompare(b.dataset.speakingDay))[0];
        this.section.insertBefore(day, next ?? null);
        this.days.set(key, day);
        return day;
    }
}
