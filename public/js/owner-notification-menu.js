(function () {
    'use strict';

    function safeOwnerUrl(raw, origin) {
        if (typeof raw !== 'string') return null;
        try {
            const url = new URL(raw, origin);
            return url.origin === origin && url.pathname.startsWith('/owner/') ? url.href : null;
        } catch (error) { return null; }
    }

    function noticeRow(notice, context) {
        const link = context.document.createElement('a');
        link.className = 'owner-notification-row';
        link.href = safeOwnerUrl(notice.url, context.origin) || safeOwnerUrl(notice.inbox_url, context.origin) || context.inbox;
        const symbol = context.document.createElement('span');
        symbol.className = 'owner-notification-symbol';
        symbol.setAttribute('aria-hidden', 'true');
        const icon = context.document.createElement('i');
        icon.className = 'ti tabler-calendar';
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
        link.append(symbol, copy);
        if (notice.unread) {
            const dot = context.document.createElement('span');
            dot.className = 'owner-notification-unread';
            dot.setAttribute('role', 'img');
            dot.setAttribute('aria-label', context.unread);
            link.append(dot);
        }
        return link;
    }

    function validNotices(notices) {
        return Array.isArray(notices) && notices.length <= 5 && notices.every(notice => notice && typeof notice.title === 'string'
            && typeof notice.text === 'string' && typeof notice.time === 'string' && typeof notice.unread === 'boolean'
            && (notice.url === null || typeof notice.url === 'string') && typeof notice.inbox_url === 'string');
    }

    function mount(container, environment) {
        const toggle = container.querySelector('[data-owner-menu-toggle]');
        const panel = container.querySelector('[data-owner-menu-panel]');
        const status = container.querySelector('[data-owner-menu-status]');
        const items = container.querySelector('[data-owner-menu-items]');
        const retry = container.querySelector('[data-owner-menu-retry]');
        const readAll = container.querySelector('[data-owner-read-all]');
        const context = { document: environment.document, origin: environment.location.origin, inbox: toggle.href, unread: container.dataset.menuUnread };
        let request = null;
        let marking = false;
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-controls', 'owner-notifications-panel');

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
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
        }
        toggle.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            if (!panel.hidden) { close(); return; }
            panel.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            load();
        });
        retry.addEventListener('click', load);
        environment.document.addEventListener('click', event => { if (!container.contains(event.target)) close(); });
        environment.document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !panel.hidden) { close(); toggle.focus(); }
        });
        readAll.addEventListener('click', async () => {
            if (marking || request) return;
            marking = true;
            readAll.disabled = true;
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
                status.textContent = container.dataset.menuReadDone;
                const badge = toggle.querySelector('[data-calendar-unread]');
                badge.hidden = true;
                badge.textContent = '0';
                const label = toggle.dataset.calendarUnreadLabel.replace(':count', '0');
                toggle.setAttribute('aria-label', label);
                toggle.title = label;
            } catch (error) {
                status.textContent = container.dataset.menuReadFailed;
                retry.hidden = false;
            } finally {
                environment.clearTimeout(timeout);
                marking = false;
            }
        });
        environment.addEventListener('pagehide', () => request?.abort(), { once: true });
    }

    if (typeof module !== 'undefined' && module.exports) module.exports = { safeOwnerUrl, validNotices, noticeRow, mount };
    if (typeof document !== 'undefined') {
        const container = document.querySelector('[data-owner-notification-menu]');
        if (container) mount(container, window);
    }
}());
