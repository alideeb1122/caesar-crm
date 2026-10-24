(() => {
    'use strict';
    // In-place catalog choices for the visa request form. Without this script the GET fallback card stays in charge.
    // Only the hidden request-{field} inputs are posted: editing the visible text clears the chosen ID at once, so a label
    // never stands for an old ID. Nothing here touches personal fields, files or the idempotency key, and nothing navigates.
    if (typeof fetch !== 'function' || typeof AbortController !== 'function') return;
    const root = document.querySelector('[data-visa-request-choices]');
    const form = document.querySelector('form[data-visa-request-form]');
    const modeField = document.getElementById('request-request_mode');
    if (!root || !form || !modeField) return;
    const messages = JSON.parse(root.dataset.messages || '{}');
    // Same contract as VisaRequestInput: a visa never carries a service, a service never a visa type, other neither.
    const notForMode = { visa: ['service'], service: ['type'], other: ['type', 'service'] };
    const field = name => document.getElementById('request-' + name);
    // An empty choice is disabled so it is never posted, exactly like the server-rendered page. A data-keep-empty field
    // (a selected entry-correction choice) stays enabled so its emptied value is posted as a deliberate clear.
    const setField = (input, value) => { input.value = value; input.disabled = value === '' && !('keepEmpty' in input.dataset); };
    const label = item => item.name_ar + (item.name_en ? ' — ' + item.name_en : '');

    const syncRoute = required => {
        for (const cell of form.querySelectorAll('[data-route-field]')) {
            const input = cell.querySelector('input');
            // Keep the typed value in memory when the user explicitly changes mode, but never submit an inapplicable route.
            cell.hidden = !required;
            input.disabled = !required;
            input.required = required;
        }
    };
    const syncCustomSupplier = chosen => {
        const cell = form.querySelector('[data-custom-supplier]');
        const input = field('custom_supplier_name');
        if (!cell || !input) return;
        // A new request needs a supplier: without a catalog choice the other-name field is shown and required.
        const show = !chosen;
        cell.hidden = !show;
        input.disabled = !show;
        input.required = show && 'requireSupplier' in form.dataset;
    };

    const combos = {};
    const changed = (kind, item) => {
        if (kind === 'country') {
            // Types and services belong to one country: a new or cleared country resets them and any route requirement.
            for (const child of ['type', 'service']) if (combos[child]) combos[child].clear();
            syncRoute(false);
        } else if (kind === 'service') {
            syncRoute(Boolean(item && item.route));
        } else if (kind === 'supplier') {
            syncCustomSupplier(Boolean(item));
        }
    };

    const combo = element => {
        const kind = element.dataset.combo;
        const hidden = field(element.dataset.field);
        const input = element.querySelector('[data-combo-input]');
        const list = element.querySelector('[data-combo-list]');
        const status = element.querySelector('[data-combo-status]');
        const more = element.querySelector('[data-combo-more]');
        const min = Number(element.dataset.min || 0);
        let chosenLabel = hidden.value === '' ? '' : input.value;
        let items = [];
        let active = -1;
        let query = '';
        let page = 0;
        let lastPage = 0;
        let timer = null;
        let controller = null;
        let ticket = 0;

        const say = message => { status.textContent = message || ''; };
        const close = () => {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        };
        // Any newer action makes every earlier response stale.
        const cancel = () => {
            if (timer !== null) clearTimeout(timer);
            timer = null;
            if (controller) controller.abort();
            controller = null;
            ticket += 1;
            element.removeAttribute('aria-busy');
        };
        const hideInactive = () => { const notice = element.querySelector('[data-combo-inactive]'); if (notice) notice.hidden = true; };
        const forget = () => {
            if (hidden.value === '') return;
            setField(hidden, '');
            chosenLabel = '';
            hideInactive();
            changed(kind, null);
        };
        const render = () => {
            list.textContent = '';
            items.forEach((item, index) => {
                const option = document.createElement('li');
                option.id = 'choice-' + kind + '-option-' + index;
                option.className = 'list-group-item list-group-item-action';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', String(String(item.id) === hidden.value));
                const ar = document.createElement('span');
                ar.className = 'd-block fw-medium';
                ar.setAttribute('lang', 'ar');
                ar.setAttribute('dir', 'rtl');
                ar.textContent = item.name_ar;
                option.appendChild(ar);
                if (item.name_en) {
                    const en = document.createElement('span');
                    en.className = 'd-block small text-body-secondary';
                    en.setAttribute('lang', 'en');
                    en.setAttribute('dir', 'ltr');
                    en.textContent = item.name_en;
                    option.appendChild(en);
                }
                if (item.route && messages.route) {
                    // Transport services are found here: the marker says the departure and destination fields will follow.
                    const route = document.createElement('span');
                    route.className = 'd-block small';
                    route.setAttribute('data-route-marker', '');
                    route.textContent = messages.route;
                    option.appendChild(route);
                }
                // Retain input focus for the mouse, and select on click so touch and assistive activation work too.
                option.addEventListener('mousedown', event => event.preventDefault());
                option.addEventListener('click', () => choose(item));
                list.appendChild(option);
            });
            list.hidden = items.length === 0;
            input.setAttribute('aria-expanded', String(items.length > 0));
            more.hidden = page >= lastPage;
        };
        const fail = message => {
            items = [];
            page = lastPage = 0;
            render();
            close();
            say(message);
        };
        const load = async (text, wanted) => {
            cancel();
            const mine = ticket;
            const url = new URL(root.dataset.optionsUrl, window.location.href);
            url.searchParams.set('kind', kind);
            url.searchParams.set('lang', root.dataset.locale || 'ar');
            url.searchParams.set('page', String(wanted));
            if (text !== '') url.searchParams.set('q', text);
            if (kind === 'type' || kind === 'service') {
                const country = field('country_id');
                if (!country || country.value === '') { fail(messages.countryFirst); return; }
                url.searchParams.set('country_id', country.value);
            }
            controller = new AbortController();
            element.setAttribute('aria-busy', 'true');
            say(messages.loading);
            let response;
            let body = null;
            try {
                response = await fetch(url.href, {
                    credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                try { body = await response.json(); } catch { body = null; }
            } catch {
                if (mine === ticket) { element.removeAttribute('aria-busy'); fail(messages.failed); }
                return;
            }
            if (mine !== ticket) return;
            element.removeAttribute('aria-busy');
            controller = null;
            if (response.status === 401 || response.status === 419) {
                fail(messages.session);
                // The form script keeps the draft and offers same-account renewal; nothing redirects from here.
                document.dispatchEvent(new Event('workspace:session-expired', { cancelable: true }));
                return;
            }
            if (response.status === 403) { fail(messages.forbidden); return; }
            // A failure is never shown as an empty result.
            if (response.status !== 200 || !body || !Array.isArray(body.items)) {
                fail(body && body.errors && body.errors.q ? String(body.errors.q[0]) : messages.failed);
                return;
            }
            if (body.short) { fail(messages.short); return; }
            query = text;
            page = Number(body.page) || 1;
            lastPage = Number(body.last_page) || 1;
            items = wanted === 1 ? body.items : items.concat(body.items);
            render();
            say(items.length === 0 ? (text === '' ? messages.none : messages.empty)
                : String(messages.count || '').replace(':shown', String(items.length)).replace(':total', String(body.total)));
        };
        const schedule = () => {
            cancel();
            items = [];
            page = lastPage = 0;
            render();
            more.hidden = true;
            close();
            const text = input.value.trim();
            if (text.length < min) { fail(min > 0 ? messages.short : ''); return; }
            timer = setTimeout(() => { timer = null; load(text, 1); }, 250);
        };
        const choose = item => {
            cancel();
            const previous = hidden.value;
            setField(hidden, String(item.id));
            chosenLabel = label(item);
            input.value = chosenLabel;
            hideInactive();
            close();
            more.hidden = true;
            say('');
            if (previous !== hidden.value || kind !== 'country') changed(kind, item);
        };
        const move = step => {
            if (items.length === 0) return;
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            const options = list.children;
            if (options[active]) options[active].classList.remove('active');
            active = (active + step + items.length) % items.length;
            options[active].classList.add('active');
            input.setAttribute('aria-activedescendant', options[active].id);
            if (options[active].scrollIntoView) options[active].scrollIntoView({ block: 'nearest' });
        };

        input.addEventListener('input', () => {
            if (input.value !== chosenLabel) forget();
            schedule();
        });
        input.addEventListener('focus', () => { if (hidden.value === '' && items.length === 0) schedule(); });
        input.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                move(event.key === 'ArrowDown' ? 1 : -1);
            } else if (event.key === 'Enter' && !list.hidden) {
                // Enter picks the highlighted entry and never submits the form while the list is open.
                event.preventDefault();
                if (active >= 0) choose(items[active]);
            } else if (event.key === 'Escape' && !list.hidden) {
                event.preventDefault();
                close();
            }
        });
        input.addEventListener('blur', close);
        // Avoid closing the list on mouse-down: that moves the button before mouse-up and can swallow the click.
        more.addEventListener('mousedown', event => event.preventDefault());
        more.addEventListener('click', () => load(query, page + 1));

        return {
            // Clears the choice, its text and any pending lookup (used when the country or request type changes).
            clear: () => {
                cancel();
                forget();
                input.value = '';
                chosenLabel = '';
                items = [];
                page = lastPage = 0;
                render();
                close();
                say('');
            },
        };
    };

    for (const element of root.querySelectorAll('[data-combo]')) combos[element.dataset.combo] = combo(element);
    const modeButtons = Array.from(root.querySelectorAll('[data-mode]'));
    for (const button of modeButtons) {
        button.addEventListener('click', () => {
            const mode = button.dataset.mode;
            setField(modeField, mode);
            for (const other of modeButtons) {
                const pressed = other === button;
                other.setAttribute('aria-pressed', String(pressed));
                other.classList.remove(pressed ? 'btn-outline-primary' : 'btn-primary');
                other.classList.add(pressed ? 'btn-primary' : 'btn-outline-primary');
            }
            // Only IDs the new type cannot carry are cleared; the country and supplier stay.
            for (const kind of ['type', 'service']) {
                const off = notForMode[mode].includes(kind);
                const cell = root.querySelector('[data-combo-cell="' + kind + '"]');
                if (cell) cell.hidden = off;
                if (off && combos[kind]) {
                    combos[kind].clear();
                    if (kind === 'service') syncRoute(false);
                }
            }
        });
    }
    root.hidden = false;
    const fallback = document.querySelector('[data-choices-fallback]');
    if (fallback) fallback.hidden = true;
})();
