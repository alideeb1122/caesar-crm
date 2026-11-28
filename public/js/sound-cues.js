'use strict';

/*
 * ANNOUNCEMENT-ALERTS sound cues, off until the user turns them on (per browser) and never required: the page text, badges
 * and the notification center stay the source of truth, and a browser that blocks audio changes nothing else.
 * - success / error: the one-time outcome of a submitted action, read from the page the server rendered after it
 *   (a session flash, so a reload or a later visit does not repeat it).
 * - announcement: the bell summary's newest unread announcement notice id. It plays only for an id above the last one
 *   this browser saw for this account; the first sight is a silent baseline, so old unread rows, navigation, refreshes and
 *   other open tabs (sharing the stored id) do not replay it. Nothing plays while the site is closed.
 */
(function () {
    const PREFERENCE = 'caesar.sound-cues';
    const CUES = ['announcement', 'success', 'error'];

    function enabled(storage) {
        try { return storage.getItem(PREFERENCE) === 'on'; } catch (error) { return false; }
    }

    function create(environment, options) {
        const storage = options.storage;
        const seenKey = PREFERENCE + '.announcement.' + options.account;
        const players = {};
        const blocked = () => { if (options.onBlocked) options.onBlocked(); return 'blocked'; };

        function player(cue) {
            if (!players[cue]) {
                players[cue] = new environment.Audio(options.sources[cue]);
                players[cue].preload = 'auto';
            }
            return players[cue];
        }

        function play(cue) {
            if (!CUES.includes(cue) || !options.sources[cue] || !enabled(storage)) return Promise.resolve('skipped');
            try {
                const audio = player(cue);
                audio.currentTime = 0;
                return Promise.resolve(audio.play()).then(() => 'played', blocked);
            } catch (error) {
                return Promise.resolve(blocked());
            }
        }

        /** latest is null when nothing is unread: that is the baseline 0, so the account's first announcement still plays. */
        function announcement(latest) {
            if (latest === null) latest = 0;
            if (!Number.isSafeInteger(latest) || latest < 0) return Promise.resolve('none');
            let previous;
            try {
                const stored = storage.getItem(seenKey);
                previous = stored !== null && /^(0|[1-9][0-9]{0,15})$/.test(stored) ? Number(stored) : null;
                if (previous !== null && latest <= previous) return Promise.resolve('seen');
                // Claim the id before playing, so another tab reading it next stays silent.
                storage.setItem(seenKey, String(latest));
            } catch (error) {
                return Promise.resolve('none');
            }
            return previous === null ? Promise.resolve('baseline') : play('announcement');
        }

        /** Inside the user's click: prepares the players so a later cue is less likely to be blocked. */
        function prime() {
            for (const cue of CUES) {
                try { if (options.sources[cue]) player(cue).load(); } catch (error) { /* playback stays optional */ }
            }
        }

        return { play, announcement, prime };
    }

    function mountToggle(button, status, environment, storage, cues) {
        const state = button.querySelector('[data-sound-state]');
        const icon = button.querySelector('[data-sound-icon]');
        function render() {
            const on = enabled(storage);
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
            state.textContent = on ? button.dataset.soundOn : button.dataset.soundOff;
            icon.className = 'ti ' + (on ? 'tabler-volume' : 'tabler-volume-3');
        }
        button.addEventListener('click', () => {
            const on = !enabled(storage);
            try {
                storage.setItem(PREFERENCE, on ? 'on' : 'off');
            } catch (error) {
                status.textContent = button.dataset.soundUnavailable;
                return;
            }
            status.textContent = '';
            render();
            if (on) cues.prime();
        });
        environment.addEventListener('storage', event => { if (event.key === PREFERENCE) render(); });
        button.hidden = false;
        render();
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = { PREFERENCE, enabled, create, mountToggle };
    if (typeof document === 'undefined') return;
    const button = document.querySelector('[data-sound-cues]');
    if (!button || typeof window.Audio !== 'function') return;
    let storage;
    try { storage = window.localStorage; storage.getItem(PREFERENCE); } catch (error) { return; }
    const status = document.querySelector('[data-sound-status]');
    const cues = create(window, {
        storage, account: button.dataset.soundAccount,
        sources: { announcement: button.dataset.soundAnnouncement, success: button.dataset.soundSuccess, error: button.dataset.soundError },
        onBlocked: () => { status.textContent = button.dataset.soundBlocked; }
    });
    mountToggle(button, status, window, storage, cues);
    // The Owner's calendar-only summary has no announcement field, so it never reaches the announcement cue.
    document.addEventListener('notification-summary', event => {
        if (event.detail && Object.hasOwn(event.detail, 'latest_announcement')) cues.announcement(event.detail.latest_announcement);
    });
    const outcome = document.body.dataset.soundOutcome;
    if (outcome === 'success' || outcome === 'error') cues.play(outcome);
}());
