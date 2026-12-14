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
 * Захват, предпросмотр и передача голосового сообщения браузера.
 *
 * @module mod_smoothlingua/speaking_recorder
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const profiles = [
    {mimeType: 'audio/webm;codecs=opus', audioBitsPerSecond: 32000, filename: 'recording.webm'},
    {mimeType: 'audio/mp4;codecs=mp4a.40.2', audioBitsPerSecond: 64000, filename: 'recording.m4a'},
];

/**
 * Запрашивает предпочтения, которые браузер понимает.
 *
 * @returns {Object} Ограничения аудиозахвата.
 */
const inputConstraints = () => {
    const supported = navigator.mediaDevices.getSupportedConstraints();
    const audio = {channelCount: {ideal: 1}, sampleRate: {ideal: 48000}};
    ['echoCancellation', 'noiseSuppression', 'autoGainControl'].forEach(name => {
        if (supported[name]) {
            audio[name] = {ideal: true};
        }
    });
    return {audio};
};

/**
 * Сопоставляет сбой доступа к устройству с подписью для пользователя.
 *
 * @param {Error} error Исключение getUserMedia.
 * @returns {string} Ключ локализации.
 */
const captureFailure = error => ({
    NotAllowedError: 'speakingmicrophonepermission',
    SecurityError: 'speakingmicrophonepermission',
    NotFoundError: 'speakingmicrophonemissing',
    DevicesNotFoundError: 'speakingmicrophonemissing',
}[error.name] ?? 'speakingmicrophonecapture');

/** Владеет дорожками и предварительным просмотром одной записи. */
export default class SpeakingRecorder {
    /**
     * @param {HTMLFormElement} form Форма отправки.
     * @param {number} maxBytes Предел полезной нагрузки.
     * @param {Function} announce Объявление состояния.
     * @param {Function} error Сообщение об ошибке.
     * @param {Function} onDiscard Уведомление об удалении готовой записи.
     */
    constructor(form, maxBytes, announce, error, onDiscard) {
        this.record = form.querySelector('[data-speaking-record]');
        this.stop = form.querySelector('[data-speaking-stop]');
        this.discard = form.querySelector('[data-speaking-discard]');
        this.preview = form.querySelector('[data-speaking-preview]');
        this.maxBytes = maxBytes;
        this.announce = announce;
        this.error = error;
        this.onDiscard = onDiscard;
        this.version = 0;
        this.busy = false;
        this.recording = null;
        this.url = null;
        this.stream = null;
        this.media = null;
        this.record.hidden = false;
        this.record.addEventListener('click', () => this.start());
        this.stop.addEventListener('click', () => this.finish());
        this.discard.addEventListener('click', () => {
            this.reset();
            this.record.focus();
        });
    }

    /** Запрашивает микрофон и пробует поддерживаемые профили по приоритету. */
    async start() {
        if (this.busy) {
            return;
        }
        this.error('');
        const mediaRecorder = window.MediaRecorder;
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !mediaRecorder?.isTypeSupported) {
            this.error('speakingrecordunsupported');
            return;
        }
        const supported = profiles.filter(profile => mediaRecorder.isTypeSupported(profile.mimeType));
        if (!supported.length) {
            this.error('speakingrecordunsupported');
            return;
        }
        if (this.maxBytes < 1) {
            this.error('speakingvoiceoversize');
            return;
        }
        this.reset();
        const version = this.version;
        this.busy = true;
        let stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia(inputConstraints());
        } catch (error) {
            if (this.version === version) {
                this.busy = false;
                this.error(captureFailure(error));
            }
            return;
        }
        if (this.version !== version) {
            stream.getTracks().forEach(track => track.stop());
            return;
        }
        this.stream = stream;
        for (const profile of supported) {
            if (this.tryProfile(profile)) {
                this.stop.hidden = false;
                this.stop.focus();
                this.record.hidden = true;
                this.announce('speakingrecording');
                return;
            }
        }
        this.fail('speakingrecordfailed');
    }

    /**
     * Настраивает накопление одной ограниченной записи.
     *
     * @param {Object} profile Параметры контейнера и кодека.
     * @param {string} profile.mimeType MIME контейнера и кодек.
     * @param {number} profile.audioBitsPerSecond Целевой битрейт.
     * @param {string} profile.filename Имя для передачи формы.
     * @returns {boolean} Профиль запущен.
     */
    tryProfile({mimeType, audioBitsPerSecond, filename}) {
        try {
            const media = new MediaRecorder(this.stream, {mimeType, audioBitsPerSecond});
            const chunks = [];
            let bytes = 0;
            media.ondataavailable = ({data}) => {
                if (this.media !== media) {
                    return;
                }
                bytes += data.size;
                if (bytes > this.maxBytes) {
                    this.fail('speakingvoiceoversize');
                } else if (data.size > 0) {
                    chunks.push(data);
                }
            };
            media.onstop = () => {
                if (this.media === media) {
                    this.ready(new Blob(chunks, {type: mimeType}), filename);
                }
            };
            media.onerror = () => {
                if (this.media === media) {
                    this.fail('speakingrecordfailed');
                }
            };
            media.start(1000);
            this.media = media;
            return true;
        } catch {
            return false;
        }
    }

    /** Завершает захват по действию пользователя. */
    finish() {
        if (this.media?.state === 'recording') {
            this.media.stop();
            this.stream.getTracks().forEach(track => track.stop());
        }
    }

    /**
     * Показывает готовое аудио без автоматического воспроизведения.
     *
     * @param {Blob} blob Записанные байты.
     * @param {string} filename Транспортное имя.
     */
    ready(blob, filename) {
        const focused = this.stop === document.activeElement;
        this.reset();
        if (blob.size === 0) {
            this.error('speakingrecordfailed');
            if (focused) {
                this.record.focus();
            }
            return;
        }
        this.recording = {blob, filename};
        this.url = URL.createObjectURL(blob);
        this.preview.src = this.url;
        this.preview.hidden = false;
        this.discard.hidden = false;
        if (focused) {
            this.record.focus();
        }
        this.announce('speakingpreview');
    }

    /**
     * Освобождает ресурсы после сбоя.
     *
     * @param {string} key Сообщение об ошибке.
     */
    fail(key) {
        const focused = this.stop === document.activeElement;
        this.reset();
        if (focused) {
            this.record.focus();
        }
        this.error(key);
    }

    /** Прерывает захват и удаляет предыдущий предпросмотр. */
    reset() {
        this.version++;
        const media = this.media;
        this.media = null;
        if (media && media.state !== 'inactive') {
            media.stop();
        }
        this.stream?.getTracks().forEach(track => track.stop());
        this.stream = null;
        if (this.url !== null) {
            this.preview.removeAttribute('src');
            this.preview.load();
            URL.revokeObjectURL(this.url);
        }
        this.url = null;
        const recording = this.recording;
        this.recording = null;
        this.busy = false;
        this.record.hidden = false;
        this.stop.hidden = true;
        this.discard.hidden = true;
        this.preview.hidden = true;
        if (recording !== null) {
            this.onDiscard(recording);
        }
    }
}
