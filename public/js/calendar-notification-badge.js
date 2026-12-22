'use strict';

(function () {
    function displayNavigation(document, payload) {
        // One entry may lead to two kinds of work; its badge adds the counts that apply to this user.
        const fields = { calendar: ['unread_calendar'], finance: ['finance_attention'], visa_returned: ['visa_returned'], announcements: ['unread_announcements'],
            attendance: ['unread_attendance', 'leave_decisions'], attendance_reviews: ['attendance_reviews'], complaints: ['complaints'], complaints_hr: ['complaints_hr'],
            visa_reviews: ['visa_reviews'], visa_changes: ['visa_changes'], ground_reminders: ['ground_reminders'],
            argo_reports: ['argo_reports'], argo_updates: ['argo_updates'], argo_followups: ['argo_followups'] };
        const counts = badge => (fields[badge.dataset.navAttention] || []).map(field => payload[field]).filter(count => count !== undefined && count !== null);
        const badges = document.querySelectorAll('[data-nav-attention]');
        // Validate all fields before rendering any of them: a broken response must not leave mixed stale counts.
        for (const badge of badges) {
            if (counts(badge).some(count => !Number.isSafeInteger(count) || count < 0)) throw new Error('Invalid attention count');
        }
        for (const badge of badges) {
            const count = counts(badge).reduce((total, value) => total + value, 0);
            badge.hidden = count === 0;
            badge.textContent = badge.hidden ? '' : badge.dataset.attentionShort.replace(':count', count > 99 ? '99+' : String(count));
            badge.setAttribute('aria-label', badge.hidden ? '' : badge.dataset.attentionLabel.replace(':count', String(count)));
            badge.title = badge.hidden ? '' : badge.dataset.attentionLabel.replace(':count', String(count));
        }
    }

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
        let revision = 0;
        async function refresh() {
            if (stopped || active !== null || environment.document.visibilityState === 'hidden') return;
            active = new AbortController();
            const requestedRevision = revision;
            const timeout = environment.setTimeout(() => active?.abort(), 8000);
            try {
                const response = await environment.fetch(link.dataset.calendarUnreadUrl, {
                    credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: active.signal,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                });
                if (!response.ok) throw new Error('Calendar count unavailable');
                const payload = await response.json();
                if (!stopped && requestedRevision === revision) {
                    displayNavigation(environment.document, payload);
                    displayCount(link, Object.hasOwn(payload, 'unread_total') ? payload.unread_total : payload.unread_calendar);
                    // Shared with sound-cues.js, which decides on its own whether anything is new; failures never dispatch.
                    if (typeof environment.CustomEvent === 'function') environment.document.dispatchEvent(new environment.CustomEvent('notification-summary', { detail: payload }));
                }
            } catch (error) {
                if (!stopped && requestedRevision === revision) {
                    displayNavigation(environment.document, {});
                    displayFailure(link);
                }
            } finally {
                environment.clearTimeout(timeout);
                active = null;
                if (!stopped && requestedRevision !== revision) refresh();
            }
        }
        const timer = environment.setInterval(refresh, 60000);
        const visible = () => { if (environment.document.visibilityState !== 'hidden') refresh(); };
        const read = () => { revision++; active?.abort(); refresh(); };
        environment.document.addEventListener('visibilitychange', visible);
        environment.document.addEventListener('notification-updates-read', read);
        refresh();

        return () => {
            stopped = true;
            active?.abort();
            environment.clearInterval(timer);
            environment.document.removeEventListener('visibilitychange', visible);
            environment.document.removeEventListener('notification-updates-read', read);
        };
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = { displayNavigation, displayCount, displayFailure, start };
    if (typeof document === 'undefined') return;
    const link = document.querySelector('[data-calendar-unread-url]');
    if (!link) return;
    let stop = start(link, window);
    window.addEventListener('pagehide', () => stop());
    window.addEventListener('pageshow', event => { if (event.persisted) stop = start(link, window); });
}());
