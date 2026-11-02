'use strict';

(function () {
    function displayCount(link, count) {
        if (!Number.isSafeInteger(count) || count < 0) throw new Error('Invalid calendar notification count');
        const badge = link.querySelector('[data-calendar-unread]');
        badge.textContent = count > 99 ? '99+' : String(count);
        badge.hidden = count === 0;
        const label = link.dataset.calendarUnreadLabel.replace(':count', String(count));
        link.setAttribute('aria-label', label);
        link.title = label;
    }

    function displayFailure(link) {
        const badge = link.querySelector('[data-calendar-unread]');
        badge.textContent = '!';
        badge.hidden = false;
        link.setAttribute('aria-label', link.dataset.calendarUnreadError);
        link.title = link.dataset.calendarUnreadError;
    }

    function start(link, environment) {
        let active = null;
        let stopped = false;
        async function refresh() {
            if (stopped || active !== null || environment.document.visibilityState === 'hidden') return;
            active = new AbortController();
            const timeout = environment.setTimeout(() => active?.abort(), 8000);
            try {
                const response = await environment.fetch(link.dataset.calendarUnreadUrl, {
                    credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: active.signal,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                });
                if (!response.ok) throw new Error('Calendar count unavailable');
                const payload = await response.json();
                if (!stopped) displayCount(link, Object.hasOwn(payload, 'unread_total') ? payload.unread_total : payload.unread_calendar);
            } catch (error) {
                if (!stopped) displayFailure(link);
            } finally {
                environment.clearTimeout(timeout);
                active = null;
            }
        }
        const timer = environment.setInterval(refresh, 60000);
        const visible = () => { if (environment.document.visibilityState !== 'hidden') refresh(); };
        environment.document.addEventListener('visibilitychange', visible);
        refresh();

        return () => {
            stopped = true;
            active?.abort();
            environment.clearInterval(timer);
            environment.document.removeEventListener('visibilitychange', visible);
        };
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = { displayCount, displayFailure, start };
    if (typeof document === 'undefined') return;
    const link = document.querySelector('[data-calendar-unread-url]');
    if (!link) return;
    let stop = start(link, window);
    window.addEventListener('pagehide', () => stop());
    window.addEventListener('pageshow', event => { if (event.persisted) stop = start(link, window); });
}());
