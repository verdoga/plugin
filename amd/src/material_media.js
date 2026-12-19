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
 * Material menus, script disclosures and native media lifecycle.
 *
 * @module     mod_smoothlingua/material_media
 * @copyright  2026 SmoothLingua
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {Dropdown} from 'bootstrap';
import {getString} from 'core/str';

const component = 'mod_smoothlingua';
const videoModule = 'media_videojs/video-lazy';
const selectors = {
    media: '[data-sl-media]',
    start: '[data-sl-media-start]',
    script: '[data-sl-script-toggle]',
    scriptPanel: '[data-sl-script-panel]',
    menu: '[data-sl-material-menu]',
    trigger: '[data-bs-toggle="dropdown"]',
    unavailable: '[hidden], [inert]',
    track: 'track[data-sl-track-error]',
};

const roots = new WeakMap();
const materials = new WeakMap();
const retired = new Map();
const silentMenus = new WeakSet();
const closingFocus = new WeakSet();
const discardDelay = 30000;
const pauseAnnouncementDelay = 180;
const originTolerance = 0.1;
let videojs;
let videojsRequested = false;
let holdingArea;
let pageHidden = false;

/**
 * Find matching nodes inside a scope, including the scope itself.
 *
 * @param {Element} scope
 * @param {string} selector
 * @returns {Element[]}
 */
const within = (scope, selector) => [
    ...(scope.matches(selector) ? [scope] : []),
    ...scope.querySelectorAll(selector),
];

/**
 * A control belongs to the current document and is reachable in its disclosure/branch.
 *
 * @param {Element} element
 * @returns {boolean}
 */
const visible = element => !pageHidden && element.isConnected && !element.closest(selectors.unavailable);

/**
 * Substitute localized arguments literally, including dollar signs in author names.
 * @param {string} key
 * @param {string|Object} param
 * @returns {Promise<string>}
 */
const localized = (key, param) => getString(key, component).then(template =>
    template.replace(/\{\$a(?:->(\w+))?\}/g, (placeholder, slot) => (slot ? param?.[slot] : param) ?? placeholder));

/**
 * Resolve a localized message only while the action's element still applies.
 *
 * @param {Object} binding
 * @param {Element} anchor
 * @param {string} key
 * @param {string|Object|Promise<string>} param
 */
const announceString = (binding, anchor, key, param) => {
    const request = ++binding.message;
    binding.anchor = anchor;
    const pausedState = key === 'materialpaused' ? materials.get(anchor) : undefined;
    let translated = Promise.resolve(param).then(value => localized(key, value));
    if (pausedState) {
        pausedState.pauseAnnouncement = request;
        // Give the native Play label time to reach assistive technology before reporting the pause.
        translated = translated.then(message => new Promise(resolve => setTimeout(resolve, pauseAnnouncementDelay, message)));
    }
    translated.then(message => {
        if (binding.message !== request || !visible(anchor) || materials.get(anchor)?.disposed) {
            return;
        }
        binding.anchor = null;
        if (!pausedState || (!pausedState.restart && !pausedState.failed
                && value(pausedState, 'paused') && !value(pausedState, 'ended'))) {
            binding.announce(message);
        }
        return;
    }).catch(() => {
        // Native controls and the visible state remain usable if localization is unavailable.
    });
};

/**
 * Resolve a native or Video.js property through the source that currently owns playback.
 *
 * @param {Object} state
 * @param {string} name
 * @returns {*} The player's current value.
 */
const value = (state, name) => state.player ? state.player[name]() : state.tag[name];

/**
 * Preserve Video.js's actual source and seek behavior.
 *
 * @param {Object} state
 */
const seekToStart = state => {
    if (state.player) {
        state.player.currentTime(0);
    } else {
        state.tag.currentTime = 0;
    }
};

/**
 * Locate the actual instance even after Video.js moves or renames the tag.
 *
 * @param {Object} state
 * @returns {Object|undefined}
 */
const findPlayer = state => {
    if (state.player || !state.videoId) {
        return state.player;
    }
    // The loader may already have resolved the same AMD module before our import callback.
    const api = videojs ?? (window.requirejs?.defined(videoModule) ? window.requirejs(videoModule) : undefined);
    return api?.getPlayer(state.videoId);
};

/**
 * Stop playback on a player or on the original media tag before native setup.
 *
 * @param {Object} state
 */
const stopPlayback = state => {
    const player = findPlayer(state);
    if (player) {
        player.pause();
    }
    if (!player || (state.attaching && !state.tag.paused)) {
        state.tag.pause();
    }
};

/**
 * Convert a confirmed seek position to a media time label.
 *
 * @param {number} seconds
 * @returns {string}
 */
const formatTime = seconds => {
    const whole = Math.max(0, Math.floor(seconds));
    const minutes = Math.floor(whole / 60);
    const remainder = String(whole % 60).padStart(2, '0');
    if (minutes < 60) {
        return `${minutes}:${remainder}`;
    }
    return `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')}:${remainder}`;
};

/**
 * Determine whether a material can still handle an explicit action.
 *
 * @param {Object|undefined} state
 * @returns {boolean}
 */
const canStart = state => Boolean(state?.tag && !state.disposed && !state.failed && !state.attaching && visible(state.element));

/**
 * Resolve Start within the root by the trusted target identity emitted by PHP.
 *
 * @param {Object} binding
 * @param {HTMLElement} link
 * @returns {Object|undefined}
 */
const startTarget = (binding, link) => {
    const element = binding.root.ownerDocument.getElementById(link.dataset.slMediaStart);
    return element && binding.root.contains(element) ? materials.get(element) : undefined;
};

/**
 * Re-evaluate the menu actions after disclosure, mount and native player setup.
 *
 * @param {Object} binding
 * @param {Element} [scope=binding.root]
 */
const refreshStarts = (binding, scope = binding.root) => {
    within(scope, selectors.start).forEach(link => {
        link.hidden = !canStart(startTarget(binding, link));
    });
};

/**
 * Invalidate an announcement whose source is about to be hidden or removed.
 * @param {Object} binding
 * @param {HTMLElement} scope
 */
const cancelAnnouncement = (binding, scope) => {
    if (binding.anchor && scope.contains(binding.anchor)) {
        ++binding.message;
        binding.anchor = null;
    }
};

/**
 * Show or announce just the error that belongs to this authorized source.
 *
 * @param {Object} state
 */
const sourceError = state => {
    if (state.failed || state.disposed) {
        return;
    }
    state.failed = true;
    state.restart = null;
    state.playing = false;
    refreshStarts(state.binding);
    const error = state.element.querySelector('[data-sl-media-error]');
    if (error) {
        error.hidden = false;
        if (visible(state.element)) {
            ++state.binding.message;
            state.binding.anchor = null;
            state.binding.announce(error.textContent.trim());
        }
    }
};

/**
 * Render a track failure without replacing audio/video errors or other tracks.
 *
 * @param {Object} state
 * @param {string} key
 * @param {string} message
 */
const showTrackError = (state, key, message) => {
    if (state.disposed || state.trackErrors.has(key)) {
        return;
    }
    state.trackErrors.add(key);
    const error = state.element.ownerDocument.createElement('p');
    error.className = 'text-danger';
    error.textContent = message;
    state.element.append(error);
    if (visible(state.element)) {
        ++state.binding.message;
        state.binding.anchor = null;
        state.binding.announce(message);
    }
};

/**
 * Cancel probes whose selection or disclosure no longer applies.
 *
 * @param {Object} state
 * @param {Set} [active] The current set of emulated selected tracks.
 */
const cancelTrackProbes = (state, active = new Set()) => {
    for (const [track, controller] of state.trackProbes) {
        if (!active.has(track)) {
            controller.abort();
            state.trackProbes.delete(track);
        }
    }
};

/**
 * Confirm the selected emulated track's HTTP availability without reading cues.
 *
 * @param {Object} state
 * @param {Object} trackElement
 */
const checkTrack = async(state, trackElement) => {
    const {track, src} = trackElement;
    if (!src || state.trackProbes.has(track) || trackElement.readyState === 2) {
        return;
    }
    const url = new URL(src, state.element.ownerDocument.baseURI);
    if (url.origin !== window.location.origin) {
        return;
    }
    const controller = new AbortController();
    state.trackProbes.set(track, controller);
    try {
        const response = await fetch(url.href, {
            method: 'HEAD', credentials: 'same-origin', mode: 'same-origin', cache: 'no-store', redirect: 'error',
            signal: controller.signal,
        });
        if (response.ok) {
            return;
        }
    } catch (error) {
        if (controller.signal.aborted) {
            return;
        }
    }
    const message = state.trackMessages.get(url.href) || await localized('materialtrackerror', track.label);
    if (!controller.signal.aborted && visible(state.element) && track.mode === 'showing' && trackElement.readyState !== 2) {
        showTrackError(state, url.href, message);
    }
};

/**
 * Ask the real player for emulated remote tracks. Native tracks emit their own errors.
 *
 * @param {Object} state
 */
const updateTracks = state => {
    if (state.disposed || !state.player || !visible(state.element)) {
        cancelTrackProbes(state);
        return;
    }
    const tracks = Array.from(state.player.remoteTextTrackEls() ?? []).filter(trackElement =>
        !(trackElement instanceof HTMLTrackElement) && trackElement.track.mode === 'showing');
    cancelTrackProbes(state, new Set(tracks.map(trackElement => trackElement.track)));
    tracks.forEach(trackElement => void checkTrack(state, trackElement).catch(() => {
        // A missing translated error never interferes with Moodle's VTT loading.
    }));
};

/**
 * Select only the subtitles published for this source, identified by the original track IDs.
 *
 * @param {Object} state
 * @returns {TextTrack[]}
 */
const ownedSubtitles = state => Array.from(value(state, 'textTracks') ?? []).filter(track =>
    track.kind === 'subtitles' && track.id.startsWith(`${state.element.id}-track-`));

/**
 * Switch text-track modes without changing the media source or its playback position.
 *
 * @param {TextTrack[]} tracks
 * @param {string|null} showingId
 */
const showSubtitles = (tracks, showingId) => {
    for (const track of tracks) {
        const mode = track.id === showingId ? 'showing' : 'disabled';
        if (track.mode !== mode) {
            track.mode = mode;
        }
    }
};

/**
 * Apply the current default at mount or when the lesson accepts a new preference.
 *
 * @param {Object} state
 */
const applySubtitles = state => {
    if (!state.tag || state.attaching || state.disposed) {
        return;
    }
    const firstId = `${state.element.id}-track-1`;
    const tracks = ownedSubtitles(state);
    const first = tracks.find(track => track.id === firstId);
    if (!first) {
        return;
    }
    const original = state.tag.querySelector(selectors.track);
    const enabled = state.binding.subtitles ?? original?.default ?? first.default ?? false;
    if (!state.player && original?.id === firstId && original.default !== enabled) {
        // The browser may still be processing its initial track selection.
        original.default = enabled;
    }
    const showingId = enabled ? firstId : null;
    showSubtitles(tracks, showingId);
    if (state.initialSelection !== undefined) {
        state.initialSelection = showingId;
    }
};

/**
 * Finish a restart only after the actual player has sought and begun playback.
 *
 * @param {Object} state
 */
const completeRestart = state => {
    const request = state.restart;
    if (!request?.started || !canStart(state) || value(state, 'paused') || request.needsMetadata) {
        return;
    }
    if (request.seekPending && (value(state, 'seeking') || value(state, 'currentTime') >= originTolerance)) {
        return;
    }
    state.position = value(state, 'currentTime');
    state.seeking = false;
    state.scrubbed = false;
    state.restart = null;
    state.playing = true;
    announceString(state.binding, state.element, 'materialrestarted', state.name);
};

/**
 * Report completion of the active seek, keeping restart's seek internal.
 *
 * @param {Object} state
 */
const onSeeked = state => {
    const currentTime = value(state, 'currentTime');
    if (state.restart) {
        if (currentTime < originTolerance) {
            state.restart.seekPending = false;
            state.position = currentTime;
            completeRestart(state);
            state.seeking = false;
            return;
        }
        if (state.restart.needsMetadata) {
            return;
        }
        state.restart = null;
    }
    if (state.player?.scrubbing()) {
        state.scrubbed = true;
        return;
    }
    const changed = Math.abs(currentTime - state.position) >= originTolerance;
    if ((state.seeking || state.scrubbed) && changed && visible(state.element) && Number.isFinite(currentTime)) {
        announceString(state.binding, state.element, 'materialseeked', {name: state.name, time: formatTime(currentTime)});
    }
    state.position = currentTime;
    state.seeking = false;
    state.scrubbed = false;
};

/**
 * Store the current volume, reporting actual changes after a player's controls are ready.
 *
 * @param {Object} state
 */
const onVolume = state => {
    const percent = Math.round(value(state, 'volume') * 100);
    const muted = value(state, 'muted');
    const changed = muted !== state.muted || (!muted && percent !== state.volume);
    state.muted = muted;
    state.volume = percent;
    if (changed && !state.attaching && visible(state.element)) {
        if (muted) {
            announceString(state.binding, state.element, 'materialmuted', state.name);
        } else {
            announceString(state.binding, state.element, 'materialvolume', {name: state.name, percent});
        }
    }
};

/**
 * Stop subsequent events from a canceled or inaccessible playback request.
 *
 * @param {Object} state
 * @returns {boolean} Whether playback was actually interrupted.
 */
const pauseMedia = state => {
    const interrupted = state.playing && !value(state, 'paused') && !value(state, 'ended');
    state.blockedPlayback ||= Boolean(state.restart || state.playPending || state.seekGesture || state.player?.scrubbing());
    state.restart = null;
    state.playing = false;
    state.playPending = false;
    state.seeking = false;
    state.scrubbed = false;
    state.seekGesture = false;
    state.pauseOnSetup = !state.player || state.attaching;
    cancelTrackProbes(state);
    stopPlayback(state);
    return interrupted;
};

/**
 * Keep hidden media silent and announce a confirmed ordinary play once.
 *
 * @param {Object} state
 */
const onPlaying = state => {
    state.playPending = false;
    state.seekGesture = false;
    if (state.blockedPlayback || !visible(state.element)) {
        pauseMedia(state);
        return;
    }
    if (value(state, 'paused') || state.attaching) {
        return;
    }
    if (state.restart) {
        state.restart.started = true;
        completeRestart(state);
        return;
    }
    if (!state.playing) {
        state.playing = true;
        announceString(state.binding, state.element, 'materialplaying', state.name);
    }
};

/**
 * Ignore the pause generated by Start and by programmatic scope handling.
 *
 * @param {Object} state
 */
const onPause = state => {
    if (state.restart?.technicalPause) {
        state.restart.technicalPause = false;
        return;
    }
    if (!value(state, 'paused')) {
        return;
    }
    state.playPending = false;
    if (state.seekGesture || state.player?.scrubbing()) {
        return;
    }
    state.restart = null;
    if (state.playing && visible(state.element) && !value(state, 'ended')) {
        announceString(state.binding, state.element, 'materialpaused', state.name);
    }
    state.playing = false;
};

/**
 * Report rejection of the live restart request.
 *
 * @param {Object} state
 * @param {Object} request
 */
const restartFailed = (state, request) => {
    if (state.restart === request) {
        state.restart = null;
        announceString(state.binding, state.element, 'materialrestartfailed', state.name);
    }
};

/**
 * Finish an early seek when the source's metadata becomes usable.
 *
 * @param {Object} state
 */
const onMetadata = state => {
    const request = state.restart;
    state.position = value(state, 'currentTime');
    if (request?.needsMetadata && canStart(state) && value(state, 'readyState') > 0) {
        request.needsMetadata = false;
        request.seekPending = state.position >= originTolerance;
        try {
            if (request.seekPending) {
                seekToStart(state);
            }
            completeRestart(state);
        } catch (error) {
            restartFailed(state, request);
        }
    }
    if (state.initialSelection !== undefined && value(state, 'readyState') > 0) {
        // Video.js may preselect by language when metadata first arrives. Keep the actual selected VTT.
        showSubtitles(ownedSubtitles(state), state.initialSelection);
        state.initialSelection = undefined;
    }
    updateTracks(state);
};

/**
 * Preserve the transient activation for the actual play call.
 *
 * @param {Object} state
 */
const startFromBeginning = state => {
    const seekPending = value(state, 'currentTime') >= originTolerance || value(state, 'seeking');
    const request = {
        seekPending,
        needsMetadata: seekPending && value(state, 'readyState') === 0,
        started: false,
        technicalPause: !value(state, 'paused'),
    };
    state.blockedPlayback = false;
    state.pauseOnSetup = false;
    state.seekGesture = false;
    state.restart = request;
    state.playing = false;
    state.seeking = false;
    state.scrubbed = false;
    try {
        stopPlayback(state);
        if (value(state, 'readyState') > 0) {
            seekToStart(state);
        }
        const playing = state.player ? state.player.play() : state.tag.play();
        playing?.then(() => {
            if (state.restart === request && value(state, 'readyState') >= 3) {
                onPlaying(state);
            }
            return;
        }).catch(() => restartFailed(state, request));
    } catch (error) {
        restartFailed(state, request);
    }
};

/**
 * Attach the same state transitions to the current native event source.
 *
 * @param {Object} state
 */
const listenForPlayback = state => {
    const events = {
        play: () => {
            if (state.blockedPlayback || !visible(state.element)) {
                pauseMedia(state);
            } else {
                if (state.pauseAnnouncement === state.binding.message) {
                    cancelAnnouncement(state.binding, state.element);
                }
                state.playPending = true;
            }
        },
        playing: () => onPlaying(state),
        pause: () => onPause(state),
        ended: () => {
            state.playing = false;
            state.playPending = false;
            state.restart = null;
        },
        loadstart: () => {
            state.position = value(state, 'currentTime');
            state.seeking = false;
            state.scrubbed = false;
        },
        seeking: () => {
            state.seeking = value(state, 'readyState') > 0;
        },
        seeked: () => onSeeked(state),
        timeupdate: () => {
            if (state.scrubbed && !state.player.scrubbing() && !value(state, 'seeking')) {
                onSeeked(state);
            } else if (!state.seeking && !state.scrubbed && !value(state, 'seeking')) {
                state.position = value(state, 'currentTime');
            }
        },
        volumechange: () => onVolume(state),
        loadedmetadata: () => onMetadata(state),
        error: () => sourceError(state),
    };
    const {player, tag} = state;
    for (const [event, handler] of Object.entries(events)) {
        if (player) {
            player.on(event, handler);
        } else {
            tag.addEventListener(event, handler);
        }
    }
    state.unlisten = () => {
        for (const [event, handler] of Object.entries(events)) {
            if (player) {
                player.off(event, handler);
            } else {
                tag.removeEventListener(event, handler);
            }
        }
    };
};

/**
 * Use Video.js controls once their true instance is available.
 *
 * @param {Object} state
 * @param {Object} player
 */
const adoptPlayer = (state, player) => {
    if (!state || state.disposed || state.player || !state.element.contains(player.el())) {
        return;
    }
    state.unlisten();
    state.player = player;
    state.attaching = true;
    listenForPlayback(state);
    refreshStarts(state.binding);
    player.ready(() => {
        if (state.disposed) {
            return;
        }
        if (state.pauseOnSetup || !visible(state.element)) {
            pauseMedia(state);
        }
        state.attaching = false;
        state.pauseOnSetup = false;
        state.volume = Math.round(player.volume() * 100);
        state.muted = player.muted();
        state.trackList = player.textTracks();
        if (player.readyState() === 0 && ownedSubtitles(state).length) {
            state.initialSelection = null;
        }
        state.trackListener = () => {
            if (state.initialSelection !== undefined) {
                state.initialSelection = ownedSubtitles(state).find(track => track.mode === 'showing')?.id ?? null;
            }
            updateTracks(state);
        };
        state.trackList?.addEventListener('change', state.trackListener);
        applySubtitles(state);
        if (player.error()) {
            sourceError(state);
        }
        refreshStarts(state.binding);
        onMetadata(state);
        completeRestart(state);
    });
};

/**
 * Release a retired tag or its late player, keeping the temporary area empty when idle.
 *
 * @param {string} id
 * @param {Object} [latePlayer]
 */
const discardRetired = (id, latePlayer) => {
    const item = retired.get(id);
    if (!item) {
        return;
    }
    retired.delete(id);
    clearTimeout(item.timer);
    const player = latePlayer ?? videojs?.getPlayer(id);
    if (player && holdingArea.contains(player.el())) {
        player.dispose();
    }
    item.tag.remove();
    if (!retired.size) {
        holdingArea.remove();
        holdingArea = undefined;
    }
};

/**
 * Route setup to the owning material or dispose a late player from a removed branch.
 *
 * @param {Object} player
 */
const onPlayerSetup = player => {
    const id = player.id();
    if (retired.has(id) && holdingArea.contains(player.el())) {
        queueMicrotask(() => discardRetired(id, player));
        return;
    }
    const element = player.el()?.closest(selectors.media);
    if (element) {
        adoptPlayer(materials.get(element), player);
    }
};

/**
 * Import the optional API only for markup prepared by the stock Moodle media plugin.
 */
const requestVideojs = () => {
    if (videojsRequested) {
        return;
    }
    videojsRequested = true;
    import('media_videojs/video-lazy').then(module => {
        videojs = module.default ?? module;
        videojs.hook('setup', onPlayerSetup);
        document.querySelectorAll(selectors.media).forEach(element => {
            const state = materials.get(element);
            const player = state?.videoId && findPlayer(state);
            if (player) {
                adoptPlayer(state, player);
            }
        });
        for (const id of retired.keys()) {
            const player = videojs.getPlayer(id);
            if (player) {
                onPlayerSetup(player);
            }
        }
        return;
    }).catch(() => {
        // Moodle can supply plain browser controls when Video.js is unavailable.
    });
};

/**
 * Attach the local error slot to genuine image, source and native track failures.
 *
 * @param {Object} state
 * @param {HTMLImageElement|null} image
 */
const listenForErrors = (state, image) => {
    const error = event => {
        const target = event.target;
        if (target.closest(selectors.media) !== state.element) {
            return;
        }
        if (target.matches(selectors.track)) {
            showTrackError(state, target.src, target.dataset.slTrackError);
        } else if (target === image || target.matches('source')) {
            sourceError(state);
        }
    };
    state.element.addEventListener('error', error, true);
    state.unlistenErrors = () => state.element.removeEventListener('error', error, true);
    if (state.tag?.error || (image?.complete && !image.naturalWidth)) {
        sourceError(state);
    }
};

/**
 * Discover the real media and retain only the track labels published with it.
 *
 * @param {Element} element
 * @param {Object} binding
 * @returns {Object}
 */
const registerMaterial = (element, binding) => {
    const existing = materials.get(element);
    if (existing) {
        return existing;
    }
    const tag = element.querySelector('audio, video');
    const state = {
        element, binding, tag, name: element.dataset.slMediaName,
        position: tag?.currentTime, volume: Math.round(tag?.volume * 100), muted: tag?.muted,
        playing: Boolean(tag && !tag.paused && !tag.ended && tag.readyState >= 3 && tag.currentTime > 0),
        trackProbes: new Map(), trackErrors: new Set(), trackMessages: new Map(),
    };
    materials.set(element, state);
    listenForErrors(state, element.querySelector('img'));
    if (!tag) {
        return state;
    }
    listenForPlayback(state);
    const vjs = tag.closest('.mediaplugin_videojs') && (tag.closest('.video-js[id]') ?? tag);
    state.videoId = vjs?.id.startsWith('id_videojs_') ? vjs.id : undefined;
    if (state.videoId) {
        tag.querySelectorAll(selectors.track).forEach(track => state.trackMessages.set(track.src, track.dataset.slTrackError));
        requestVideojs();
        const player = findPlayer(state);
        if (player) {
            adoptPlayer(state, player);
        }
    }
    applySubtitles(state);
    tag.querySelectorAll(selectors.track).forEach(track => {
        if (track.readyState === HTMLTrackElement.ERROR) {
            showTrackError(state, track.src, track.dataset.slTrackError);
        }
    });
    return state;
};

/**
 * Discover new materials inserted by the page owner.
 *
 * @param {Object} binding
 * @param {MutationRecord[]} mutations
 */
const onMaterialChanges = (binding, mutations) => {
    let changed = false;
    for (const mutation of mutations) {
        if (mutation.type === 'attributes' && !mutation.target.matches(selectors.start)) {
            changed = true;
            continue;
        }
        for (const node of mutation.addedNodes) {
            if (node.nodeType === Node.ELEMENT_NODE) {
                const inserted = within(node, selectors.media);
                inserted.forEach(element => registerMaterial(element, binding));
                changed ||= Boolean(inserted.length || within(node, selectors.start).length);
            }
        }
    }
    if (changed) {
        refreshStarts(binding);
    }
};

/**
 * Close a menu silently while its owning page action handles focus and speech.
 *
 * @param {Element} toggle
 * @param {boolean} removing
 */
const closeMenu = (toggle, removing) => {
    const dropdown = Dropdown.getInstance(toggle);
    if (!dropdown) {
        return;
    }
    silentMenus.add(toggle);
    dropdown.hide();
    silentMenus.delete(toggle);
    if (removing) {
        dropdown.dispose();
    }
};

/**
 * Preserve native Bootstrap focus and react to its actual menu lifecycle.
 *
 * @param {Object} binding
 * @param {Event} event
 */
const onMenu = (binding, event) => {
    const trigger = event.target;
    const menu = trigger.matches(selectors.trigger) && trigger.closest(selectors.menu);
    if (!menu || silentMenus.has(trigger)) {
        return;
    }
    const name = menu.dataset.slMenuName;
    if (event.type === 'show.bs.dropdown') {
        refreshStarts(binding, menu);
    } else if (event.type === 'hide.bs.dropdown') {
        if (menu.contains(menu.ownerDocument.activeElement) || menu.contains(event.clickEvent?.target ?? null)) {
            closingFocus.add(trigger);
        }
    } else if (event.type === 'hidden.bs.dropdown') {
        if (closingFocus.delete(trigger) && visible(trigger)) {
            trigger.focus({preventScroll: true});
        }
        announceString(binding, trigger, 'playerclosed', localized('materialactions', name));
    } else {
        announceString(binding, trigger, 'playeropened', localized('materialactions', name));
    }
};

/**
 * Apply a script disclosure to its own authorized panel.
 *
 * @param {Object} binding
 * @param {HTMLButtonElement} toggle
 */
const toggleScript = (binding, toggle) => {
    const element = toggle.closest(selectors.media);
    const panel = binding.root.ownerDocument.getElementById(toggle.getAttribute('aria-controls'));
    if (!element?.contains(panel) || !panel.matches(selectors.scriptPanel) || !visible(toggle)) {
        return;
    }
    const opening = panel.hidden;
    toggle.setAttribute('aria-expanded', String(opening));
    panel.hidden = !opening;
    announceString(binding, toggle, opening ? 'playeropened' : 'playerclosed', toggle.getAttribute('aria-label'));
};

/**
 * Run only actual material controls, leaving downloads and links to the browser.
 *
 * @param {Object} binding
 * @param {MouseEvent} event
 */
const onMaterialClick = (binding, event) => {
    const toggle = event.target.closest(selectors.script);
    const link = event.target.closest(selectors.start);
    if (toggle) {
        toggleScript(binding, toggle);
    }
    if (!link || event.defaultPrevented || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
        return;
    }
    event.preventDefault();
    const state = startTarget(binding, link);
    if (!visible(link) || !canStart(state)) {
        return;
    }
    const trigger = link.closest(selectors.menu)?.querySelector(selectors.trigger);
    if (trigger) {
        closeMenu(trigger, false);
        trigger.focus({preventScroll: true});
    }
    startFromBeginning(state);
};

/**
 * Allow a deliberate new control action and recognize Video.js's temporary scrub pause.
 * @param {Event} event
 */
const onPlayerInput = event => {
    const playerElement = event.target.closest('audio, video, .video-js');
    const state = playerElement && materials.get(playerElement.closest(selectors.media));
    if (!state || !visible(state.element)) {
        return;
    }
    state.blockedPlayback = false;
    state.pauseOnSetup = false;
    if (event.type === 'pointerdown' || event.type === 'keydown') {
        state.seekGesture = event.type === 'pointerdown' && state.playing && Boolean(event.target.closest('.vjs-progress-control'));
    }
};

/**
 * Bind the stable root to its own status callback and newly inserted materials.
 *
 * @param {HTMLElement} root
 * @param {Function} announce
 * @param {boolean} [subtitles] The effective lesson preference for new players.
 */
export const bind = (root, announce, subtitles) => {
    if (roots.has(root)) {
        return;
    }
    const binding = {root, announce, subtitles, message: 0};
    roots.set(root, binding);
    root.addEventListener('click', event => onMaterialClick(binding, event));
    root.addEventListener('keydown', event => {
        if (event.key === ' ' && !event.repeat && event.target.matches(selectors.start) && visible(event.target)) {
            event.preventDefault();
            event.target.click();
        }
    });
    for (const event of ['pointerdown', 'keydown', 'click']) {
        root.addEventListener(event, onPlayerInput, true);
    }
    for (const event of ['show.bs.dropdown', 'shown.bs.dropdown', 'hide.bs.dropdown', 'hidden.bs.dropdown']) {
        root.addEventListener(event, notification => onMenu(binding, notification));
    }
    within(root, selectors.media).forEach(element => registerMaterial(element, binding));
    refreshStarts(binding);
    const observer = new MutationObserver(mutations => onMaterialChanges(binding, mutations));
    observer.observe(root, {childList: true, subtree: true, attributes: true, attributeFilter: ['hidden', 'inert']});
};

/**
 * Find the binding that owns a mounted replacement or hidden area.
 *
 * @param {HTMLElement} scope
 * @returns {Object|undefined}
 */
const bindingFor = scope => {
    for (let ancestor = scope; ancestor; ancestor = ancestor.parentElement) {
        const binding = roots.get(ancestor);
        if (binding) {
            return binding;
        }
    }
    return undefined;
};

/**
 * Apply an accepted change once and retain it for subsequently inserted players.
 *
 * @param {HTMLElement} scope
 * @param {boolean} enabled
 */
export const setSubtitles = (scope, enabled) => {
    const binding = bindingFor(scope);
    if (!binding || binding.subtitles === enabled) {
        return;
    }
    binding.subtitles = enabled;
    within(binding.root, selectors.media).forEach(element => {
        const state = materials.get(element);
        if (state) {
            applySubtitles(state);
        } else {
            registerMaterial(element, binding);
        }
    });
};

/**
 * Pause the players in a scope that is being hidden, preserving their current position.
 *
 * @param {HTMLElement} scope
 * @returns {boolean} Whether a playing source was interrupted.
 */
export const pause = scope => {
    const binding = bindingFor(scope);
    if (!binding) {
        return false;
    }
    cancelAnnouncement(binding, scope);
    let interrupted = false;
    within(scope, selectors.media).forEach(element => {
        const state = registerMaterial(element, binding);
        if (state.tag && !state.disposed) {
            interrupted = pauseMedia(state) || interrupted;
        }
    });
    within(scope, `${selectors.menu} ${selectors.trigger}`).forEach(trigger => closeMenu(trigger, false));
    return interrupted;
};

/**
 * Immediately detach all media resources and reset the original native element.
 *
 * @param {HTMLMediaElement} tag
 */
const clearTag = tag => {
    for (const name of tag.getAttributeNames()) {
        if (name !== 'id') {
            tag.removeAttribute(name);
        }
    }
    if ('srcObject' in tag) {
        tag.srcObject = null;
    }
    tag.replaceChildren();
    tag.preload = 'none';
    tag.load();
};

/**
 * Give the stock loader's already captured ID a bounded, resource-free lifetime.
 * @param {HTMLMediaElement} tag
 * @param {string} id
 */
const retireTag = (tag, id) => {
    clearTag(tag);
    if (!holdingArea) {
        holdingArea = tag.ownerDocument.createElement('div');
        holdingArea.hidden = true;
        holdingArea.setAttribute('inert', '');
        tag.ownerDocument.body.append(holdingArea);
    }
    holdingArea.append(tag);
    retired.set(id, {tag, timer: setTimeout(() => discardRetired(id), discardDelay)});
};

/**
 * Permanently remove runtime capabilities and release listeners before the DOM is replaced.
 *
 * @param {HTMLElement} scope
 */
export const dispose = scope => {
    const binding = bindingFor(scope);
    if (!binding) {
        return;
    }
    cancelAnnouncement(binding, scope);
    within(scope, `${selectors.menu} ${selectors.trigger}`).forEach(trigger => closeMenu(trigger, true));
    within(scope, selectors.media).forEach(element => {
        const state = registerMaterial(element, binding);
        if (state.disposed) {
            return;
        }
        state.disposed = true;
        state.unlistenErrors();
        if (!state.tag) {
            const image = element.querySelector('img');
            image?.removeAttribute('srcset');
            image?.removeAttribute('src');
            return;
        }
        state.unlisten();
        state.trackList?.removeEventListener('change', state.trackListener);
        pauseMedia(state);
        const player = findPlayer(state);
        if (player) {
            player.dispose();
        } else if (state.videoId) {
            retireTag(state.tag, state.videoId);
        } else {
            clearTag(state.tag);
        }
    });
};

window.addEventListener('pagehide', () => {
    pageHidden = true;
    for (const id of retired.keys()) {
        discardRetired(id);
    }
});
window.addEventListener('pageshow', () => {
    pageHidden = false;
});

/**
 * Bind a standalone text document's native menu and its single status line.
 *
 * @param {string} rootId
 */
export const initStandalone = rootId => {
    const root = document.getElementById(rootId);
    const status = root?.querySelector('[data-sl-status]');
    if (!status || !root.matches('[data-sl-material-standalone]')) {
        return;
    }
    let revision = 0;
    bind(root, message => {
        const live = ++revision;
        status.textContent = '';
        requestAnimationFrame(() => requestAnimationFrame(() => {
            if (live === revision && visible(status)) {
                status.textContent = message;
            }
        }));
    });
};
