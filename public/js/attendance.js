/*
 * S12-ATT1c attendance clock. Progressive enhancement over native POST forms that already work without JavaScript.
 * Before a command is sent, its fixed intent (account, command, attempt key and payload) is kept in sessionStorage under the
 * signed-in account; while it is pending every other clock command stays disabled. An unknown result (timeout, network,
 * HTML, 5xx...) keeps it pending: the reader can check the outcome or retry the SAME request with the SAME key, which the
 * server replays instead of recording twice. Nothing is ever shown as done until the server says so, nothing is queued
 * offline, and server text is only inserted as text. No background polling.
 */
(function (root) {
    'use strict';

    const PREFIX = 'caesar.attendance.pending.';
    const TIMEOUT_MS = 20000;
    const KEY = /^[A-Za-z0-9-]{16,64}$/;
    const FIELDS = { clock_in: ['type'], clock_out: ['session_id', 'version', 'type'] };

    function storageKey(account) {
        return PREFIX + account;
    }

    function validPending(value, account) {
        if (!value || typeof value !== 'object' || value.account !== account || !Object.prototype.hasOwnProperty.call(FIELDS, value.command)) {
            return false;
        }
        if (typeof value.key !== 'string' || !KEY.test(value.key) || !value.payload || typeof value.payload !== 'object') {
            return false;
        }
        const fields = FIELDS[value.command];
        return Object.keys(value.payload).length === fields.length && fields.every(field => typeof value.payload[field] === 'string' && value.payload[field] !== '');
    }

    /** { ok: false } when storage cannot be read; another account's attempt is never returned. */
    function readPending(storage, account) {
        let raw;
        try {
            raw = storage.getItem(storageKey(account));
        } catch (error) {
            return { ok: false, pending: null };
        }
        if (raw === null || raw === undefined) {
            return { ok: true, pending: null };
        }
        try {
            const value = JSON.parse(raw);
            return { ok: true, pending: validPending(value, account) ? value : null };
        } catch (error) {
            return { ok: true, pending: null };
        }
    }

    function encode(fields) {
        return Object.keys(fields).map(name => encodeURIComponent(name) + '=' + encodeURIComponent(fields[name])).join('&');
    }

    const positive = value => Number.isSafeInteger(value) && value > 0;
    const STATUSES = ['open', 'completed', 'pending_review', 'voided'];

    /**
     * The core result of THIS pending command: the frozen movement (positive event ID, its own command and type, a work day
     * and an explicit UTC instant), kept apart from the session's current state (positive ID and version, a known status)
     * and the replay flag. A clock out must name the session it targeted, at a newer version. Anything else is unknown.
     */
    function validResult(value, pending) {
        if (!value || typeof value !== 'object' || typeof value.replayed !== 'boolean' || !pending) {
            return false;
        }
        const event = value.event;
        const session = value.session;
        if (!event || typeof event !== 'object' || !session || typeof session !== 'object') {
            return false;
        }
        if (!positive(event.id) || event.event_type !== pending.command || event.session_type !== pending.payload.type
            || !/^\d{4}-\d{2}-\d{2}$/.test(event.work_date) || !/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/.test(event.occurred_at_utc)) {
            return false;
        }
        if (!positive(session.id) || !positive(session.version) || STATUSES.indexOf(session.status) === -1) {
            return false;
        }
        return pending.command !== 'clock_out'
            || (session.id === Number(pending.payload.session_id) && session.version > Number(pending.payload.version));
    }

    /** Maps a response to a decision; only a well-formed result of this pending command is "done" or a definite refusal. */
    function classify(result, attempt, pending) {
        const body = result.body && typeof result.body === 'object' ? result.body : null;
        if (result.status === 200 && body) {
            if (attempt && Object.prototype.hasOwnProperty.call(body, 'outcome') && body.outcome === null) {
                return { kind: 'absent' };
            }
            return validResult(attempt ? body.outcome : body, pending) ? { kind: 'done' } : { kind: 'unknown' };
        }
        // A refusal is decided before anything is written (no attempt row), so the pending intent may be dropped; a key
        // conflict is not: something else used this key, so its outcome stays to be checked.
        if (!attempt && (result.status === 422 || result.status === 403) && body && typeof body.message === 'string'
            && (result.status === 403 || (body.refused === true && body.field !== 'idempotency_key'))) {
            return { kind: 'refused', message: body.message };
        }
        if (result.status === 401) {
            return { kind: 'session' };
        }
        if (result.status === 419) {
            return { kind: 'expired' };
        }
        if (result.status === 429) {
            return { kind: 'throttled' };
        }
        return { kind: 'unknown' };
    }

    function utcMillis(text) {
        const match = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})/.exec(typeof text === 'string' ? text : '');
        return match ? Date.UTC(+match[1], +match[2] - 1, +match[3], +match[4], +match[5], +match[6]) : NaN;
    }

    /** Advisory only: server instants plus the time since this page loaded; never used to decide anything. */
    function elapsedText(template, openedAt, serverNow, sinceLoadMs) {
        const seconds = Math.floor((utcMillis(serverNow) - utcMillis(openedAt) + sinceLoadMs) / 1000);
        if (typeof template !== 'string' || !Number.isFinite(seconds) || seconds < 0) {
            return '';
        }
        return template.replace(':hours', String(Math.floor(seconds / 3600))).replace(':minutes', String(Math.floor((seconds % 3600) / 60)).padStart(2, '0'));
    }

    /**
     * env: { storage, fetch, account, urls: { clock_in, clock_out }, attemptUrl, token(), texts, view, reload,
     * setTimer, clearTimer, makeAbort }. view: message, clearMessage, pending(text, login), clearPending, busy, lock, live.
     */
    function createClock(env) {
        let pending = null;
        let inflight = false;
        let sequence = 0;
        const text = key => (env.texts && typeof env.texts[key] === 'string' ? env.texts[key] : '');

        function forget() {
            pending = null;
            try {
                env.storage.removeItem(storageKey(env.account));
            } catch (error) {
                // Nothing else to do: the record is unusable without storage anyway.
            }
        }

        async function request(url, init) {
            const controller = env.makeAbort ? env.makeAbort() : null;
            const timer = env.setTimer(() => controller && controller.abort(), TIMEOUT_MS);
            try {
                const response = await env.fetch(url, Object.assign({}, init, { credentials: 'same-origin', signal: controller ? controller.signal : undefined }));
                let body = null;
                try {
                    body = await response.json();
                } catch (error) {
                    body = null;
                }
                return { status: response.status, body };
            } catch (error) {
                return { status: 0, body: null };
            } finally {
                env.clearTimer(timer);
            }
        }

        function settle(outcome, unknownText) {
            switch (outcome.kind) {
                case 'done':
                    forget();
                    env.view.clearPending();
                    env.view.live(text('recorded'));
                    env.reload();
                    break;
                case 'refused':
                    // The shown state may be stale (an automatic closure, another tab): keep the buttons locked and
                    // offer a reload of the server state instead of a new attempt from this panel.
                    forget();
                    env.view.clearPending();
                    env.view.message(outcome.message);
                    env.view.refresh(true);
                    break;
                case 'absent':
                    env.view.pending(text('not_found_yet'), false);
                    break;
                case 'session':
                    env.view.pending(text('session_ended'), true);
                    break;
                case 'expired':
                    env.view.pending(text('expired'), false);
                    break;
                case 'throttled':
                    env.view.pending(text('throttled'), false);
                    break;
                default:
                    env.view.pending(text(unknownText), false);
            }
            return outcome.kind;
        }

        async function run(url, init, attempt, unknownText, busyText) {
            const record = pending;
            const mine = ++sequence;
            inflight = true;
            env.view.busy(true);
            env.view.live(busyText);
            const result = await request(url, init);
            if (mine !== sequence) {
                return 'stale';
            }
            inflight = false;
            env.view.busy(false);
            return settle(classify(result, attempt, record), unknownText);
        }

        function send() {
            const record = pending;
            const headers = { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8', 'X-CSRF-TOKEN': env.token(), 'X-Requested-With': 'XMLHttpRequest' };
            const body = encode(Object.assign({}, record.payload, { idempotency_key: record.key }));
            return run(env.urls[record.command], { method: 'POST', headers, body }, false, 'outcome_unknown', text('sending'));
        }

        return {
            /** 'pending' | 'ready' | 'native' (storage unusable: let the native forms submit). */
            recover() {
                const read = readPending(env.storage, env.account);
                if (!read.ok) {
                    env.view.message(text('storage_unavailable'));
                    return 'native';
                }
                pending = read.pending;
                if (pending) {
                    env.view.lock(true);
                    env.view.pending(text('recovered'), false);
                }
                return pending ? 'pending' : 'ready';
            },
            /** Stores the fixed intent before any fetch; returns 'sent', 'blocked' or 'native'. */
            begin(command, form) {
                if (pending || inflight) {
                    return 'blocked';
                }
                const record = { account: env.account, command, key: form.key, payload: form.payload };
                if (!validPending(record, env.account)) {
                    return 'native';
                }
                try {
                    env.storage.setItem(storageKey(env.account), JSON.stringify(record));
                } catch (error) {
                    env.view.message(text('storage_unavailable'));
                    return 'native';
                }
                pending = record;
                env.view.clearMessage();
                env.view.lock(true);
                this.sending = send();
                return 'sent';
            },
            check() {
                if (!pending || inflight) {
                    return Promise.resolve(null);
                }
                const query = encode({ command: pending.command, key: pending.key });
                const url = env.attemptUrl + (env.attemptUrl.indexOf('?') === -1 ? '?' : '&') + query;
                return run(url, { method: 'GET', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }, true, 'check_failed', text('checking'));
            },
            /** The same command, key and payload as the original; never a new key. */
            retry() {
                return !pending || inflight ? Promise.resolve(null) : send();
            },
            /** Leaving the page: a late answer must not change anything; the pending intent stays stored. */
            cancel() {
                sequence++;
                inflight = false;
                // BFCache can restore this same DOM. Keep the intent, but never strand its recovery controls as busy.
                env.view.busy(false);
                env.view.live('');
                if (pending) {
                    env.view.pending(text('recovered'), false);
                }
            },
            pending: () => pending,
        };
    }

    function parse(json) {
        try {
            const value = JSON.parse(json || '{}');
            return value && typeof value === 'object' ? value : {};
        } catch (error) {
            return {};
        }
    }

    function mount(doc, win) {
        const panel = doc.querySelector('[data-attendance-clock]');
        if (!panel) {
            return null;
        }
        const find = selector => panel.querySelector(selector);
        const forms = Array.prototype.slice.call(panel.querySelectorAll('form[data-attendance-command]'));
        const message = find('[data-attendance-message]');
        const box = find('[data-attendance-pending]');
        const boxText = find('[data-attendance-pending-text]');
        const login = find('[data-attendance-login]');
        const live = find('[data-attendance-live]');
        const check = find('[data-attendance-check]');
        const retry = find('[data-attendance-retry]');
        const refresh = find('[data-attendance-refresh]');
        const texts = parse(panel.dataset.texts);
        let storage = null;
        try {
            storage = win.sessionStorage;
        } catch (error) {
            storage = null;
        }
        const view = {
            message(value) { message.textContent = value; message.hidden = !value; },
            clearMessage() { message.textContent = ''; message.hidden = true; },
            pending(value, needsLogin) { boxText.textContent = value; box.hidden = false; login.hidden = !needsLogin; },
            clearPending() { boxText.textContent = ''; box.hidden = true; login.hidden = true; },
            busy(on) { panel.setAttribute('aria-busy', on ? 'true' : 'false'); check.disabled = on; retry.disabled = on; },
            lock(on) { forms.forEach(form => Array.prototype.forEach.call(form.querySelectorAll('button'), button => { button.disabled = on; })); },
            live(value) { live.textContent = value; },
            refresh(on) { if (refresh) { refresh.hidden = !on; } },
        };
        const clock = createClock({
            storage, fetch: (url, init) => win.fetch(url, init), account: panel.dataset.account, texts, view,
            urls: { clock_in: panel.dataset.clockInUrl, clock_out: panel.dataset.clockOutUrl }, attemptUrl: panel.dataset.attemptUrl,
            token: () => panel.dataset.csrf || '', reload: () => win.location.reload(),
            setTimer: (callback, ms) => win.setTimeout(callback, ms), clearTimer: id => win.clearTimeout(id),
            makeAbort: () => (typeof win.AbortController === 'function' ? new win.AbortController() : null),
        });
        const mode = clock.recover();
        forms.forEach(form => form.addEventListener('submit', event => {
            if (mode === 'native') {
                return;
            }
            const command = form.dataset.attendanceCommand;
            const field = name => { const input = form.querySelector('input[name="' + name + '"]'); return input ? input.value : ''; };
            const payload = {};
            (FIELDS[command] || []).forEach(name => { payload[name] = field(name); });
            if (clock.begin(command, { key: field('idempotency_key'), payload }) !== 'native') {
                event.preventDefault();
            }
        }));
        check.addEventListener('click', () => clock.check());
        retry.addEventListener('click', () => clock.retry());

        const elapsed = find('[data-attendance-elapsed]');
        let timer = null;
        if (elapsed && typeof texts.elapsed === 'string') {
            const loaded = Date.now();
            const update = () => {
                const value = elapsedText(texts.elapsed, elapsed.dataset.openedAt, elapsed.dataset.serverNow, Date.now() - loaded);
                elapsed.textContent = value;
                elapsed.hidden = value === '';
            };
            update();
            timer = win.setInterval(update, 60000);
        }
        win.addEventListener('pagehide', () => {
            if (timer !== null) {
                win.clearInterval(timer);
            }
            clock.cancel();
        });
        return clock;
    }

    /**
     * The in-place person lookup (same pattern as the supplier chooser): each call aborts the previous request and only the
     * latest may update the list; a malformed answer is a failure, never an empty list.
     */
    function createLookup(options) {
        let token = 0;
        let controller = null;
        const lookup = function (raw) {
            const q = String(raw).trim();
            token += 1;
            const mine = token;
            if (controller) {
                controller.abort();
            }
            controller = options.makeAbort ? options.makeAbort() : null;
            if (q.length < 2) {
                options.busy(false);
                options.status(options.messages.short);
                return Promise.resolve('short');
            }
            options.status(options.messages.loading);
            options.busy(true);
            const url = options.url + (options.url.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q);
            return options.fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: controller ? controller.signal : undefined })
                .then(response => response.json().then(body => ({ status: response.status, body })))
                .then(result => {
                    if (mine !== token) {
                        return 'stale';
                    }
                    options.busy(false);
                    if (result.status === 401) {
                        options.status(options.messages.session);
                        return 'session';
                    }
                    const items = result.status === 200 && result.body && Array.isArray(result.body.items) ? result.body.items : null;
                    if (!items || !items.every(item => item && positive(item.id) && typeof item.label === 'string')) {
                        options.status(options.messages.failed);
                        return 'failed';
                    }
                    options.render(items);
                    options.status(items.length === 0 ? options.messages.empty : String(options.messages.results).replace(':count', String(items.length)));
                    return 'ok';
                })
                .catch(() => {
                    if (mine !== token) {
                        return 'stale';
                    }
                    options.busy(false);
                    options.status(options.messages.failed);
                    return 'failed';
                });
        };
        lookup.cancel = function () {
            token += 1;
            options.busy(false);
            if (controller) {
                controller.abort();
                controller = null;
            }
        };
        return lookup;
    }

    /**
     * One searchable person combobox over the no-JS search and radios (which are then disabled and hidden). Typing clears
     * the chosen ID at once; a list opens from 2 characters after a pause, and only a click or Enter on a highlighted
     * entry chooses, never the first match by itself. Labels are written with textContent only.
     */
    function mountPerson(doc, win, box) {
        const combo = box.querySelector('[data-attendance-person-combo]');
        const fallback = box.querySelector('[data-attendance-person-fallback]');
        if (!combo || !fallback || typeof win.fetch !== 'function') {
            return null;
        }
        const input = combo.querySelector('[data-attendance-person-input]');
        const hidden = combo.querySelector('[data-attendance-person-id]');
        const list = combo.querySelector('[data-attendance-person-list]');
        const live = combo.querySelector('[data-attendance-person-live]');
        const data = box.dataset;
        // The error summary links to #attendance-user, so the combobox takes that ID over from the fallback group.
        fallback.id = 'attendance-user-fallback';
        fallback.disabled = true;
        fallback.hidden = true;
        input.id = 'attendance-user';
        combo.querySelector('label').setAttribute('for', 'attendance-user');
        hidden.disabled = false;
        combo.hidden = false;
        let chosen = hidden.value === '' ? '' : input.value;
        let items = [];
        let active = -1;
        let timer = null;
        const say = text => { live.textContent = text || ''; };
        const close = () => {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        };
        let choose;
        const render = () => {
            list.replaceChildren();
            items.forEach((item, index) => {
                const option = doc.createElement('li');
                option.id = 'attendance-user-option-' + index;
                option.className = 'list-group-item list-group-item-action';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', String(String(item.id) === hidden.value));
                option.setAttribute('dir', 'auto');
                option.textContent = item.label;
                option.addEventListener('mousedown', event => event.preventDefault());
                option.addEventListener('click', () => choose(item));
                list.appendChild(option);
            });
            list.hidden = items.length === 0;
            input.setAttribute('aria-expanded', String(items.length > 0));
        };
        const lookup = createLookup({
            url: data.optionsUrl, fetch: (url, init) => win.fetch(url, init),
            makeAbort: () => (typeof win.AbortController === 'function' ? new win.AbortController() : null),
            messages: { short: data.messageShort, loading: data.messageLoading, empty: data.messageEmpty, failed: data.messageFailed, session: data.messageSession, results: data.messageResults },
            status: say, busy: on => combo.setAttribute('aria-busy', on ? 'true' : 'false'),
            render: found => { items = found.slice(0, 25); render(); },
        });
        const reset = () => {
            win.clearTimeout(timer);
            timer = null;
            lookup.cancel();
            items = [];
            render();
            close();
        };
        choose = item => {
            reset();
            hidden.value = String(item.id);
            chosen = item.label;
            input.value = chosen;
            say('');
        };
        const schedule = () => {
            reset();
            const text = input.value.trim();
            if (text.length < 2) {
                say(text === '' ? '' : data.messageShort);
                return;
            }
            timer = win.setTimeout(() => { timer = null; lookup(text); }, 250);
        };
        const move = step => {
            if (items.length === 0) {
                return;
            }
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            const options = list.children;
            if (options[active]) { options[active].className = 'list-group-item list-group-item-action'; }
            active = active < 0 ? (step > 0 ? 0 : items.length - 1) : (active + step + items.length) % items.length;
            options[active].className = 'list-group-item list-group-item-action active';
            input.setAttribute('aria-activedescendant', options[active].id);
        };
        input.addEventListener('input', () => {
            // An edited query never keeps the previous person silently.
            if (input.value !== chosen) {
                hidden.value = '';
                chosen = '';
            }
            schedule();
        });
        input.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                move(event.key === 'ArrowDown' ? 1 : -1);
            } else if (event.key === 'Enter' && !list.hidden) {
                // Enter picks the highlighted entry and never submits the filters while the list is open.
                event.preventDefault();
                if (active >= 0) { choose(items[active]); }
            } else if (event.key === 'Escape' && !list.hidden) {
                event.preventDefault();
                close();
            } else if (event.key === 'Tab') {
                close();
            }
        });
        input.addEventListener('blur', close);
        return { value: () => hidden.value, choose: item => choose(item) };
    }

    root.CaesarAttendance = { storageKey, validPending, validResult, readPending, encode, classify, utcMillis, elapsedText, createClock, mount, createLookup, mountPerson };
    if (root.document && root.document.querySelector) {
        mount(root.document, root);
        Array.prototype.forEach.call(root.document.querySelectorAll('[data-attendance-person]'), box => mountPerson(root.document, root, box));
    }
})(typeof window !== 'undefined' ? window : globalThis);
