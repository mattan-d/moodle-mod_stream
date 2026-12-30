define(['jquery', 'core/ajax', 'core/str', 'core/modal', 'core/notification'], function($, ajax, str, Modal, Notification) {
    'use strict';

    /**
     * Playlist autoplay for the original Stream iframe embed.
     *
     * Primary: postMessage from VideoTube {context:'stream', action:'ended'}.
     * Fallback: duration timer after the learner engages the player.
     */

    var config = {
        autoplaynext: false,
        durations: {}
    };

    var timerState = {
        timeoutId: null,
        intervalId: null,
        token: 0,
        remainingMs: 0,
        deadline: 0,
        paused: false,
        armedForId: null,
        playlistItem: null,
        container: null
    };

    var activeContext = {
        playlistItem: null,
        container: null
    };

    /**
     * @param {jQuery} container
     * @return {boolean}
     */
    var isAutoplayNextEnabled = function(container) {
        if (config.autoplaynext) {
            return true;
        }
        var attr = container.attr('data-autoplaynext');
        if (typeof attr !== 'undefined' && attr !== null && attr !== '') {
            return attr === '1' || attr === 'true';
        }
        return !!Number(container.data('autoplaynext'));
    };

    /**
     * @param {*} value
     * @return {number}
     */
    var parseDurationSeconds = function(value) {
        if (value === null || typeof value === 'undefined' || value === '') {
            return 0;
        }
        if (typeof value === 'number' && !isNaN(value)) {
            return Math.max(0, Math.floor(value));
        }
        var text = String(value).trim();
        if (/^\d+(\.\d+)?$/.test(text)) {
            return Math.max(0, Math.floor(parseFloat(text)));
        }
        var parts = text.split(':');
        if (!parts.length || parts.length > 3) {
            return 0;
        }
        var seconds = 0;
        var multiplier = 1;
        for (var i = parts.length - 1; i >= 0; i--) {
            var part = parseInt(parts[i], 10);
            if (isNaN(part)) {
                return 0;
            }
            seconds += part * multiplier;
            multiplier *= 60;
        }
        return Math.max(0, seconds);
    };

    /**
     * @param {jQuery} playlistItem
     * @return {string}
     */
    var getItemId = function(playlistItem) {
        var id = playlistItem.attr('data-identifier');
        if (typeof id === 'undefined' || id === null || id === '') {
            id = playlistItem.data('identifier');
        }
        return String(id);
    };

    /**
     * @param {jQuery} playlistItem
     * @return {number}
     */
    var getItemDurationSeconds = function(playlistItem) {
        var id = getItemId(playlistItem);
        if (id && Object.prototype.hasOwnProperty.call(config.durations, id)) {
            var fromConfig = parseDurationSeconds(config.durations[id]);
            if (fromConfig > 0) {
                return fromConfig;
            }
        }

        var seconds = parseDurationSeconds(playlistItem.attr('data-duration-seconds'));
        if (seconds > 0) {
            return seconds;
        }
        seconds = parseDurationSeconds(playlistItem.data('durationSeconds'));
        if (seconds > 0) {
            return seconds;
        }
        seconds = parseDurationSeconds(playlistItem.data('duration-seconds'));
        if (seconds > 0) {
            return seconds;
        }
        return parseDurationSeconds(playlistItem.find('.playlist-item-duration').first().text());
    };

    var clearAutoplayTimer = function() {
        if (timerState.timeoutId) {
            window.clearTimeout(timerState.timeoutId);
            timerState.timeoutId = null;
        }
        if (timerState.intervalId) {
            window.clearInterval(timerState.intervalId);
            timerState.intervalId = null;
        }
        timerState.token += 1;
        timerState.remainingMs = 0;
        timerState.deadline = 0;
        timerState.paused = false;
        timerState.armedForId = null;
        timerState.playlistItem = null;
        timerState.container = null;
    };

    /**
     * @param {jQuery} playlistItem
     * @param {jQuery} container
     */
    var playNextItem = function(playlistItem, container) {
        if (!playlistItem || !container || !container.length) {
            return;
        }
        if (!isAutoplayNextEnabled(container)) {
            return;
        }
        if (!playlistItem.hasClass('active')) {
            return;
        }
        var next = playlistItem.nextAll('.playlist-item').first();
        if (!next.length) {
            return;
        }
        loadPlaylistItem(next, true);
    };

    /**
     * @param {jQuery} playlistItem
     * @param {jQuery} container
     * @param {number} delayMs
     */
    var startCountdown = function(playlistItem, container, delayMs) {
        clearAutoplayTimer();

        timerState.token += 1;
        var token = timerState.token;
        timerState.playlistItem = playlistItem;
        timerState.container = container;
        timerState.armedForId = getItemId(playlistItem);
        timerState.remainingMs = delayMs;
        timerState.deadline = Date.now() + delayMs;
        timerState.paused = false;

        // Poll deadline so background timer throttling is less likely to skip the switch.
        timerState.intervalId = window.setInterval(function() {
            if (token !== timerState.token || timerState.paused) {
                return;
            }
            if (Date.now() < timerState.deadline) {
                return;
            }
            window.clearInterval(timerState.intervalId);
            timerState.intervalId = null;
            playNextItem(playlistItem, container);
        }, 500);
    };

    /**
     * @param {jQuery} playlistItem
     * @param {jQuery} container
     */
    var armAutoplayTimer = function(playlistItem, container) {
        if (!isAutoplayNextEnabled(container)) {
            return;
        }
        if (!playlistItem || !playlistItem.length || !playlistItem.hasClass('active')) {
            return;
        }

        var itemId = getItemId(playlistItem);
        if (timerState.armedForId === itemId && (timerState.intervalId || timerState.paused)) {
            // Already counting for this item.
            return;
        }

        var durationSeconds = getItemDurationSeconds(playlistItem);
        if (durationSeconds <= 0) {
            return;
        }

        var next = playlistItem.nextAll('.playlist-item').first();
        if (!next.length) {
            return;
        }

        // Small buffer so the last second is not cut off.
        startCountdown(playlistItem, container, (durationSeconds + 1) * 1000);
    };

    var pauseCountdown = function() {
        if (timerState.paused || !timerState.deadline) {
            return;
        }
        if (timerState.intervalId) {
            window.clearInterval(timerState.intervalId);
            timerState.intervalId = null;
        }
        timerState.remainingMs = Math.max(0, timerState.deadline - Date.now());
        timerState.paused = true;
    };

    var resumeCountdown = function() {
        if (!timerState.paused || !timerState.playlistItem || !timerState.container) {
            return;
        }
        if (timerState.remainingMs <= 0) {
            playNextItem(timerState.playlistItem, timerState.container);
            return;
        }
        startCountdown(timerState.playlistItem, timerState.container, timerState.remainingMs);
    };

    /**
     * Start timing after the learner clicks into the embed iframe.
     *
     * @param {jQuery} mainVideoContainer
     * @param {jQuery} playlistItem
     * @param {jQuery} container
     */
    var bindIframeEngagement = function(mainVideoContainer, playlistItem, container) {
        var iframe = mainVideoContainer.find('iframe.stream-video-iframe').first();
        if (!iframe.length) {
            // Audio-only mode uses the audio iframe.
            iframe = mainVideoContainer.find('iframe.stream-audio-iframe').first();
        }
        if (!iframe.length) {
            iframe = mainVideoContainer.find('iframe').first();
        }
        if (!iframe.length) {
            return;
        }

        var tryArmFromEngagement = function() {
            window.setTimeout(function() {
                var active = document.activeElement;
                if (active === iframe.get(0)) {
                    armAutoplayTimer(playlistItem, container);
                }
            }, 0);
        };

        $(window).off('blur.streamAutoplay').on('blur.streamAutoplay', tryArmFromEngagement);
        // focusin bubbles when the iframe receives focus (more reliable than blur alone).
        mainVideoContainer.off('focusin.streamAutoplay').on('focusin.streamAutoplay', function() {
            armAutoplayTimer(playlistItem, container);
        });
    };

    /**
     * @param {jQuery} mainVideoContainer
     * @param {jQuery} playlistItem
     * @param {jQuery} container
     * @param {boolean} autoplay
     */
    var setupPlayerTiming = function(mainVideoContainer, playlistItem, container, autoplay) {
        activeContext.playlistItem = playlistItem;
        activeContext.container = container;

        if (!isAutoplayNextEnabled(container)) {
            return;
        }

        if (autoplay) {
            // Next item was auto-advanced; playback should start via ?autoplay=1.
            var armed = false;
            var arm = function() {
                if (armed) {
                    return;
                }
                armed = true;
                armAutoplayTimer(playlistItem, container);
            };
            var iframe = mainVideoContainer.find('iframe').first();
            if (iframe.length) {
                iframe.off('load.streamAutoplay').on('load.streamAutoplay', arm);
            }
            window.setTimeout(arm, 1200);
            return;
        }

        // First / manually selected video: wait until the user engages the player.
        bindIframeEngagement(mainVideoContainer, playlistItem, container);
    };

    /**
     * @param {MessageEvent} event
     */
    var onStreamMessage = function(event) {
        var data = event.data;
        if (!data || typeof data !== 'object') {
            return;
        }
        if (data.context !== 'stream') {
            return;
        }
        if (data.action === 'seek') {
            var frame = document.querySelector('.stream-main-video iframe.stream-video-iframe, iframe.stream-video-iframe');
            if (frame && frame.contentWindow) {
                frame.contentWindow.postMessage(data, '*');
            }
            return;
        }
        if (data.action !== 'ended') {
            return;
        }
        if (!activeContext.playlistItem || !activeContext.container) {
            return;
        }
        clearAutoplayTimer();
        playNextItem(activeContext.playlistItem, activeContext.container);
    };

    /**
     * Create a modal on every supported Moodle version.
     *
     * Modal.create() was added in Moodle 4.3. Older versions only have core/modal_factory, which is
     * loaded on demand because it is deprecated and will be removed from newer versions.
     *
     * @param {Object} config
     * @return {Promise}
     */
    var createModal = function(config) {
        if (typeof Modal.create === 'function') {
            return Modal.create(config);
        }

        return new Promise(function(resolve, reject) {
            require(['core/modal_factory'], function(ModalFactory) {
                ModalFactory.create(config).then(resolve).catch(reject);
            }, reject);
        });
    };

    /**
     * Open the saved content of a video in a modal.
     *
     * @param {HTMLElement} button
     * @return {Promise}
     */
    var openVideoInfo = function(button) {
        var identifier = button.getAttribute('data-identifier');
        var source = $(button).closest('.stream-playlist-container').find('.stream-video-text-source').filter(function() {
            return this.getAttribute('data-identifier') === identifier;
        }).get(0);
        if (!source) {
            return Promise.resolve();
        }

        return createModal({
            // The modal title is rendered as HTML, so escape the plain-text video name.
            title: $('<div>').text(button.getAttribute('data-title') || '').html(),
            body: '<div class="stream-video-info-content">' + source.innerHTML + '</div>',
            large: true,
            removeOnClose: true
        }).then(function(modal) {
            modal.getRoot().addClass('stream-video-info-modal');
            if (typeof modal.setReturnElement === 'function') {
                modal.setReturnElement(button);
            }
            modal.show();
            return modal;
        }).catch(Notification.exception);
    };

    var loadPlaylistItem = function(playlistItem, autoplay) {
        var container = playlistItem.closest('.stream-playlist-container');
        var mainVideoContainer = container.find('.stream-main-video');

        if (playlistItem.hasClass('active') && !autoplay) {
            return;
        }

        clearAutoplayTimer();
        $(window).off('blur.streamAutoplay');

        var identifier = getItemId(playlistItem);
        var cmid = container.data('cmid');
        var includeaudio = container.data('includeaudio');
        var audioonly = container.data('audioonly');

        container.find('.playlist-item').removeClass('active');
        playlistItem.addClass('active');

        mainVideoContainer.html(
            '<div class="loading-overlay"><div class="spinner-border" role="status">' +
            '<span class="sr-only">Loading...</span></div></div>'
        );

        ajax.call([{
            methodname: 'mod_stream_mark_as_viewed',
            args: {
                cmid: cmid,
                videoid: identifier
            }
        }])[0].done(function() {
            if (!playlistItem.find('.playlist-viewed-badge').length) {
                str.get_string('viewed', 'mod_stream').then(function(viewedString) {
                    playlistItem.find('.playlist-item-content').append(
                        '<span class="badge badge-success playlist-viewed-badge">' + viewedString + '</span>'
                    );
                });
            }
        });

        ajax.call([{
            methodname: 'mod_stream_get_player',
            args: {
                cmid: cmid,
                identifier: identifier,
                includeaudio: !!includeaudio,
                autoplay: !!autoplay,
                audioonly: !!audioonly
            }
        }])[0].done(function(response) {
            mainVideoContainer.html(response.html);
            setupPlayerTiming(mainVideoContainer, playlistItem, container, !!autoplay);
        }).fail(function() {
            mainVideoContainer.html('<div class="alert alert-danger">Failed to load video.</div>');
        });
    };

    return {
        /**
         * @param {Object} [opts]
         * @param {boolean} [opts.autoplaynext]
         * @param {Object} [opts.durations] Map of video id → seconds
         */
        init: function(opts) {
            opts = opts || {};
            config.autoplaynext = !!opts.autoplaynext;
            config.durations = opts.durations || {};

            $('.playlist-item').on('click', function() {
                loadPlaylistItem($(this), false);
            });

            $('.stream-video-info-button').on('click', function(event) {
                // Reading about a video must not switch the one being played.
                event.stopPropagation();
                openVideoInfo(this);
            });

            window.addEventListener('message', onStreamMessage);

            if (!window.streamAiToolsBound) {
                window.streamAiToolsBound = true;
                document.addEventListener('click', function(event) {
                    var button = event.target && event.target.closest
                        ? event.target.closest('.stream-summary-button') : null;
                    if (!button) {
                        return;
                    }
                    var panel = document.getElementById(button.getAttribute('aria-controls'));
                    if (!panel) {
                        return;
                    }
                    var open = panel.hasAttribute('hidden');
                    if (open) {
                        panel.removeAttribute('hidden');
                        var summaryFrame = panel.querySelector('iframe');
                        if (summaryFrame && !summaryFrame.getAttribute('src')) {
                            summaryFrame.setAttribute('src', summaryFrame.getAttribute('data-src'));
                        }
                        panel.setAttribute('tabindex', '-1');
                        panel.focus();
                    } else {
                        panel.setAttribute('hidden', 'hidden');
                    }
                    button.setAttribute('aria-expanded', open ? 'true' : 'false');
                });
            }

            document.addEventListener('visibilitychange', function() {
                if (document.hidden) {
                    pauseCountdown();
                } else {
                    resumeCountdown();
                }
            });

            $('.stream-playlist-container').each(function() {
                var container = $(this);
                if (!isAutoplayNextEnabled(container)) {
                    return;
                }
                var active = container.find('.playlist-item.active').first();
                if (!active.length) {
                    // Single-video layout: no playlist items in DOM.
                    return;
                }
                var mainVideoContainer = container.find('.stream-main-video');
                setupPlayerTiming(mainVideoContainer, active, container, false);
            });
        }
    };
});
