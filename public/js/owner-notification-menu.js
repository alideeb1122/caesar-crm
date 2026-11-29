(function () {
    'use strict';

    function safeUrl(raw, origin, scope) {
        if (typeof raw !== 'string') return null;
        try {
            const url = new URL(raw, origin);
            return ['owner', 'staff'].includes(scope) && url.origin === origin && url.pathname.startsWith('/' + scope + '/') ? url.href : null;
        } catch (error) { return null; }
    }

    function safeOwnerUrl(raw, origin) { return safeUrl(raw, origin, 'owner'); }

    function noticeRow(notice, context) {
        const link = context.document.createElement('a');
        link.className = 'owner-notification-row';
        link.href = safeUrl(notice.url, context.origin, context.scope || 'owner') || safeUrl(notice.inbox_url, context.origin, context.scope || 'owner') || context.inbox;
        const symbol = context.document.createElement('span');
        symbol.className = 'owner-notification-symbol';
        symbol.setAttribute('aria-hidden', 'true');
        const icon = context.document.createElement('i');
        const icons = { calendar: 'calendar', attendance: 'clock', finance_failure: 'alert-circle', ground_trip: 'bus', announcement: 'speakerphone' };
        const kind = notice.type || 'calendar';
        icon.className = 'ti tabler-' + (Object.hasOwn(icons, kind) ? icons[kind] : 'bell');
        symbol.append(icon);
        const copy = context.document.createElement('span');
        copy.className = 'owner-notification-copy';
        const title = context.document.createElement('strong');
        title.textContent = notice.title;
        const text = context.document.createElement('p');
        text.textContent = notice.text;
        text.dir = 'auto';
        const time = context.document.createElement('time');
        time.textContent = notice.time;
        copy.append(title, text, time);
        if (notice.state && context.states) {
            const state = context.document.createElement('span');
            state.className = 'notification-state';
            state.dataset.noticeState = notice.state;
            state.textContent = context.states[notice.state];
            copy.append(state);
        }
        link.append(symbol, copy);
        if (notice.unread) {
            const dot = context.document.createElement('span');
            dot.className = 'owner-notification-unread';
            if (notice.state) {
                dot.setAttribute('aria-hidden', 'true');
            } else {
                dot.setAttribute('role', 'img');
                dot.setAttribute('aria-label', context.unread);
            }
            link.append(dot);
        }
        return link;
    }

    function validNotices(notices) {
        return Array.isArray(notices) && notices.length <= 5 && notices.every(notice => notice && typeof notice.title === 'string'
            && typeof notice.text === 'string' && typeof notice.time === 'string' && typeof notice.unread === 'boolean'
            && (notice.url === null || typeof notice.url === 'string') && typeof notice.inbox_url === 'string'
            && (notice.type === undefined || typeof notice.type === 'string')
            && (notice.state === undefined || ['unread', 'read', 'attention', 'reminder', 'done'].includes(notice.state)));
    }

    function mount(container, environment) {
        const toggle = container.querySelector('[data-owner-menu-toggle]');
        const panel = container.querySelector('[data-owner-menu-panel]');
        const status = container.querySelector('[data-owner-menu-status]');
        const items = container.querySelector('[data-owner-menu-items]');
        const retry = container.querySelector('[data-owner-menu-retry]');
        const readAll = container.querySelector('[data-owner-read-all]');
        const quickReadAll = container.querySelector('[data-owner-quick-read-all]');
        const quickStatus = container.querySelector('[data-owner-quick-status]');
        const context = { document: environment.document, origin: environment.location.origin, inbox: toggle.href, unread: container.dataset.menuUnread,
            scope: container.dataset.menuScope || 'owner', states: { unread: container.dataset.stateUnread, read: container.dataset.stateRead,
                attention: container.dataset.stateAttention, reminder: container.dataset.stateReminder, done: container.dataset.stateDone } };
        let request = null;
        let marking = false;
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-controls', panel.id || 'owner-notifications-panel');

        async function load() {
            if (request || marking) return;
            status.textContent = container.dataset.menuLoading;
            retry.hidden = true;
            readAll.disabled = true;
            items.replaceChildren();
            request = new AbortController();
            const timeout = environment.setTimeout(() => request?.abort(), 8000);
            try {
                const response = await environment.fetch(container.dataset.menuUrl, {
                    credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: request.signal, headers: { Accept: 'application/json' }
                });
                if (!response.ok) throw new Error('Menu unavailable');
                const payload = await response.json();
                if (!validNotices(payload.items)) throw new Error('Menu invalid');
                items.replaceChildren(...payload.items.map(notice => noticeRow(notice, context)));
                status.textContent = payload.items.length ? '' : container.dataset.menuEmpty;
                readAll.disabled = payload.items.length === 0;
            } catch (error) {
                status.textContent = container.dataset.menuUnavailable;
                retry.hidden = false;
            } finally {
                environment.clearTimeout(timeout);
                request = null;
            }
        }

        function close() {
            if (quickStatus && !marking) quickStatus.textContent = '';
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
        }
        toggle.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            if (!panel.hidden) { close(); return; }
            if (quickStatus && !marking) quickStatus.textContent = '';
            panel.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            load();
        });
        retry.addEventListener('click', load);
        environment.document.addEventListener('click', event => { if (!container.contains(event.target)) close(); });
        environment.document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !panel.hidden) { close(); toggle.focus(); }
        });
        // The header quick action and the panel button share this one POST; only the feedback target differs.
        async function markAllRead(fromQuick) {
            if (marking || request) return;
            marking = true;
            readAll.disabled = true;
            if (quickReadAll) quickReadAll.setAttribute('aria-disabled', 'true');
            if (fromQuick) quickStatus.textContent = container.dataset.menuMarking;
            const controller = new AbortController();
            const timeout = environment.setTimeout(() => controller.abort(), 8000);
            try {
                const response = await environment.fetch(container.dataset.readAllUrl, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal,
                    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': environment.document.querySelector('meta[name="csrf-token"]').content }
                });
                if (!response.ok) throw new Error('Read status unknown');
                const payload = await response.json();
                if (!Number.isSafeInteger(payload.marked) || payload.marked < 0) throw new Error('Read status invalid');
                items.querySelectorAll('.owner-notification-unread').forEach(dot => dot.remove());
                items.querySelectorAll('[data-notice-state="unread"]').forEach(label => {
                    label.dataset.noticeState = 'read';
                    label.textContent = context.states.read;
                });
                if (context.scope === 'staff') environment.document.dispatchEvent(new environment.CustomEvent('notification-updates-read'));
                if (fromQuick) quickStatus.textContent = container.dataset.menuReadDone;
                else status.textContent = container.dataset.menuReadDone;
                const badge = toggle.querySelector('[data-calendar-unread]');
                badge.hidden = true;
                badge.textContent = '0';
                const label = toggle.dataset.calendarUnreadLabel.replace(':count', '0');
                toggle.setAttribute('aria-label', label);
                toggle.title = label;
            } catch (error) {
                // A timeout or lost response may still have been saved; say it is unconfirmed rather than undone.
                if (fromQuick) {
                    quickStatus.textContent = container.dataset.menuQuickFailed;
                } else {
                    status.textContent = container.dataset.menuReadFailed;
                    retry.hidden = false;
                }
            } finally {
                environment.clearTimeout(timeout);
                marking = false;
                if (quickReadAll) quickReadAll.removeAttribute('aria-disabled');
            }
            // Opened while the quick POST was running: load() was skipped, so fetch the read-only list now.
            if (fromQuick && !panel.hidden) load();
        }
        readAll.addEventListener('click', () => markAllRead(false));
        if (quickReadAll) quickReadAll.addEventListener('click', () => markAllRead(true));
        environment.addEventListener('pagehide', () => request?.abort(), { once: true });
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = { safeUrl, safeOwnerUrl, validNotices, noticeRow, mount };
    if (typeof document !== 'undefined') {
        const container = document.querySelector('[data-owner-notification-menu]');
        if (container) mount(container, window);
    }
}());
