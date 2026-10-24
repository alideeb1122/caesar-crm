const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

class FakeElement extends EventTarget {
    constructor(tag = 'div', props = {}) {
        super();
        this.tag = tag;
        this.hidden = false;
        this.disabled = false;
        this.required = false;
        this.value = '';
        this.id = '';
        this.className = '';
        this.children = [];
        this.dataset = {};
        this.attributes = new Map();
        this.classes = new Set();
        this.ownText = '';
        this.parts = {};
        Object.assign(this, props);
        this.classList = { add: name => this.classes.add(name), remove: name => this.classes.delete(name) };
    }
    get textContent() { return this.ownText + this.children.map(child => child.textContent).join(''); }
    set textContent(value) { this.ownText = String(value); this.children = []; }
    appendChild(child) { this.children.push(child); return child; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
    removeAttribute(name) { this.attributes.delete(name); }
    querySelector(selector) { return this.parts[selector] || null; }
}

const flush = () => new Promise(resolve => setImmediate(resolve));

function page({ country = '3', countryLabel = 'الأردن — Jordan', type: typeId = '5', mode = 'visa', route = undefined, requireSupplier = true } = {}) {
    const messages = {
        loading: 'Loading', empty: 'No match', none: 'Nothing active', failed: 'Lookup failed', short: 'Type 2', session: 'Session ended',
        forbidden: 'Forbidden', count: ':shown of :total', countryFirst: 'Country first', ...(route ? { route } : {}),
    };
    const root = new FakeElement('div', { hidden: true });
    Object.assign(root.dataset, { optionsUrl: '/staff/visa/requests/options', locale: 'en', messages: JSON.stringify(messages) });
    const byId = {};
    const field = (name, value) => {
        byId['request-' + name] = new FakeElement('input', { id: 'request-' + name, value, disabled: value === '' });
        return byId['request-' + name];
    };
    field('request_mode', mode);
    field('country_id', country);
    field('visa_type_id', typeId);
    field('service_id', '');
    field('supplier_id', '');
    const custom = field('custom_supplier_name', '');
    custom.disabled = false;
    // Personal fields, the file input and the key: the choice script must never touch them.
    const untouched = { name: field('customer_name', 'عميل'), key: field('idempotency_key', 'k'.repeat(32)), files: field('attachments', '') };
    untouched.files.files = ['passport.png'];
    const combos = {};
    const cells = {};
    for (const [kind, name, value, label] of [['country', 'country_id', country, countryLabel], ['type', 'visa_type_id', typeId, typeId ? 'سياحية' : ''],
        ['service', 'service_id', '', ''], ['supplier', 'supplier_id', '', '']]) {
        const element = new FakeElement('div');
        Object.assign(element.dataset, { combo: kind, field: name, min: kind === 'supplier' ? '2' : '0' });
        const parts = {
            '[data-combo-input]': new FakeElement('input', { value: label }), '[data-combo-list]': new FakeElement('ul', { hidden: true }),
            '[data-combo-status]': new FakeElement('p'), '[data-combo-more]': new FakeElement('button', { hidden: true }),
        };
        element.parts = parts;
        combos[kind] = Object.assign(element, { input: parts['[data-combo-input]'], list: parts['[data-combo-list]'], status: parts['[data-combo-status]'], more: parts['[data-combo-more]'] });
        cells[kind] = new FakeElement('div', { hidden: kind === 'service' });
    }
    const modes = ['visa', 'service', 'other'].map(value => {
        const button = new FakeElement('button');
        button.dataset.mode = value;
        return button;
    });
    root.querySelectorAll = selector => selector === '[data-combo]' ? Object.values(combos) : selector === '[data-mode]' ? modes : [];
    root.querySelector = selector => cells[(/data-combo-cell="(\w+)"/.exec(selector) || [])[1]] || null;
    const routeCells = ['transport_from', 'transport_to'].map(name => {
        const cell = new FakeElement('div', { hidden: true });
        cell.parts = { input: field(name, '') };
        cell.parts.input.disabled = true;
        return cell;
    });
    const customCell = new FakeElement('div');
    const form = new FakeElement('form');
    if (requireSupplier) form.dataset.requireSupplier = '';
    form.querySelectorAll = selector => selector === '[data-route-field]' ? routeCells : [];
    form.querySelector = selector => selector === '[data-custom-supplier]' ? customCell : null;
    const fallback = new FakeElement('section');
    const document = new EventTarget();
    Object.assign(document, {
        querySelector: selector => ({ '[data-visa-request-choices]': root, 'form[data-visa-request-form]': form, '[data-choices-fallback]': fallback })[selector] || null,
        getElementById: id => byId[id] || null,
        createElement: tag => new FakeElement(tag),
    });
    const sessionEvents = [];
    document.addEventListener('workspace:session-expired', event => sessionEvents.push(event));
    const calls = [];
    const fetch = (url, options) => new Promise((resolve, reject) => {
        const call = { url: new URL(url), options, reject };
        call.respond = (status, body) => resolve({ status, json: async () => { if (typeof body === 'string') throw new SyntaxError('not json'); return body; } });
        calls.push(call);
    });
    let timers = new Map();
    let nextTimer = 0;
    const assigned = [];
    const window = { location: { href: 'https://crm.example.test/staff/visa/requests/create?lang=en', assign: url => assigned.push(url) } };
    runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-request-choices.js'), 'utf8'), {
        document, window, fetch, AbortController, URL, Event,
        setTimeout: callback => { nextTimer += 1; timers.set(nextTimer, callback); return nextTimer; }, clearTimeout: id => { timers.delete(id); },
    });
    const type = (kind, value) => { combos[kind].input.value = value; combos[kind].input.dispatchEvent(new Event('input')); };
    const tick = () => { const pending = [...timers.values()]; timers = new Map(); for (const callback of pending) callback(); };
    const key = (kind, name) => { const event = new Event('keydown', { cancelable: true }); event.key = name; combos[kind].input.dispatchEvent(event); return event; };
    return { root, fallback, byId, combos, cells, modes, routeCells, customCell, untouched, calls, sessionEvents, assigned, type, tick, key, timers: () => timers };
}

const items = (...names) => names.map(([id, ar, en = null, extra = {}]) => ({ id, name_ar: ar, name_en: en, ...extra }));

test('the script takes over from the no-JS fallback without changing any value', () => {
    const p = page();
    assert.equal(p.root.hidden, false);
    assert.equal(p.fallback.hidden, true);
    assert.equal(p.byId['request-country_id'].value, '3');
    assert.equal(p.calls.length, 0);
});

test('editing the visible text clears the hidden ID at once, resets dependants and searches after the debounce', async () => {
    const p = page();
    p.type('country', 'Ir');
    assert.equal(p.byId['request-country_id'].value, '');
    assert.equal(p.byId['request-country_id'].disabled, true, 'An empty choice is never posted.');
    assert.equal(p.byId['request-visa_type_id'].value, '');
    assert.equal(p.combos.type.input.value, '');
    assert.equal(p.calls.length, 0, 'Nothing is sent before the debounce.');
    p.tick();
    assert.equal(p.calls.length, 1);
    const url = p.calls[0].url;
    assert.equal(url.pathname, '/staff/visa/requests/options');
    assert.deepEqual(Object.fromEntries(url.searchParams), { kind: 'country', lang: 'en', page: '1', q: 'Ir' });
    assert.equal(p.calls[0].options.headers.Accept, 'application/json');
    assert.equal(p.calls[0].options.cache, 'no-store');
});

test('a stale response never replaces a newer one, and keyboard choice sets the ID without navigating or touching the draft', async () => {
    const p = page();
    p.type('country', 'Ir');
    p.tick();
    p.type('country', 'Ira');
    p.tick();
    assert.equal(p.calls[0].options.signal.aborted, true, 'The older lookup is aborted.');
    p.calls[1].respond(200, { items: items([9, 'العراق', 'Iraq']), page: 1, last_page: 1, total: 1 });
    await flush();
    p.calls[0].respond(200, { items: items([4, 'إيران', 'Iran']), page: 1, last_page: 1, total: 1 });
    await flush();
    assert.equal(p.combos.country.list.children.length, 1);
    assert.equal(p.combos.country.list.children[0].textContent, 'العراقIraq');
    assert.equal(p.combos.country.status.textContent, '1 of 1');
    p.key('country', 'ArrowDown');
    assert.equal(p.combos.country.input.getAttribute('aria-activedescendant'), 'choice-country-option-0');
    const enter = p.key('country', 'Enter');
    assert.equal(enter.defaultPrevented, true, 'Enter chooses and never submits the form.');
    assert.equal(p.byId['request-country_id'].value, '9');
    assert.equal(p.byId['request-country_id'].disabled, false);
    assert.equal(p.combos.country.input.value, 'العراق — Iraq');
    assert.equal(p.combos.country.list.hidden, true);
    assert.deepEqual(p.assigned, []);
    assert.equal(p.untouched.name.value, 'عميل');
    assert.equal(p.untouched.key.value, 'k'.repeat(32));
    assert.deepEqual(p.untouched.files.files, ['passport.png']);
});

test('more results load the next page and append, so every active entry is reachable', async () => {
    const p = page({ country: '', countryLabel: '', type: '' });
    p.combos.country.input.dispatchEvent(new Event('focus'));
    p.tick();
    p.calls[0].respond(200, { items: items([1, 'أ'], [2, 'ب']), page: 1, last_page: 2, total: 3 });
    await flush();
    assert.equal(p.combos.country.more.hidden, false);
    const mouseDown = new Event('mousedown', { cancelable: true });
    p.combos.country.more.dispatchEvent(mouseDown);
    assert(mouseDown.defaultPrevented, 'Blur must not move the More button before its click.');
    p.combos.country.more.dispatchEvent(new Event('click'));
    assert.equal(p.calls[1].url.searchParams.get('page'), '2');
    p.calls[1].respond(200, { items: items([3, 'ت']), page: 2, last_page: 2, total: 3 });
    await flush();
    assert.equal(p.combos.country.list.children.length, 3);
    assert.equal(p.combos.country.more.hidden, true);
    assert.equal(p.combos.country.status.textContent, '3 of 3');
    p.type('country', 'Different');
    assert.equal(p.combos.country.more.hidden, true, 'Old query pagination cannot be used while a different query is pending.');
    p.key('country', 'ArrowDown');
    assert.equal(p.combos.country.list.hidden, true, 'Keyboard cannot reopen results from the old search.');
    assert.equal(p.combos.country.input.getAttribute('aria-activedescendant'), null);
});

test('suppliers are only looked up from two characters', () => {
    const p = page();
    p.type('supplier', 'a');
    p.tick();
    assert.equal(p.calls.length, 0);
    assert.equal(p.combos.supplier.status.textContent, 'Type 2');
    p.type('supplier', 'al');
    p.tick();
    assert.equal(p.calls.length, 1);
    assert.equal(p.calls[0].url.searchParams.get('kind'), 'supplier');
});

test('session expiry dispatches the cancelable workspace event and never redirects; failures are never an empty result', async () => {
    for (const status of [401, 419]) {
        const p = page();
        p.type('country', 'Ir');
        p.tick();
        p.calls[0].respond(status, { message: 'expired' });
        await flush();
        assert.equal(p.sessionEvents.length, 1);
        assert.equal(p.sessionEvents[0].cancelable, true);
        assert.equal(p.combos.country.status.textContent, 'Session ended');
        assert.deepEqual(p.assigned, []);
        assert.equal(p.untouched.name.value, 'عميل');
    }
    for (const [status, body, expected] of [[503, { message: 'x' }, 'Lookup failed'], [500, 'not json', 'Lookup failed'], [403, {}, 'Forbidden'],
        [422, { errors: { q: ['Bad search'] } }, 'Bad search'], [200, { nothing: true }, 'Lookup failed']]) {
        const p = page();
        p.type('country', 'Ir');
        p.tick();
        p.calls[0].respond(status, body);
        await flush();
        assert.equal(p.combos.country.status.textContent, expected, String(status));
        assert.equal(p.combos.country.list.hidden, true);
        assert.notEqual(p.combos.country.status.textContent, 'No match');
    }
    const offline = page();
    offline.type('country', 'Ir');
    offline.tick();
    offline.calls[0].reject(new TypeError('offline'));
    await flush();
    assert.equal(offline.combos.country.status.textContent, 'Lookup failed');
});

test('the request type clears only the IDs it cannot carry', () => {
    const p = page();
    p.modes[2].dispatchEvent(new Event('click'));
    assert.equal(p.byId['request-request_mode'].value, 'other');
    assert.equal(p.byId['request-visa_type_id'].value, '');
    assert.equal(p.byId['request-visa_type_id'].disabled, true);
    assert.equal(p.cells.type.hidden, true);
    assert.equal(p.cells.service.hidden, true);
    assert.equal(p.byId['request-country_id'].value, '3', 'The country stays.');
    assert.equal(p.modes[2].getAttribute('aria-pressed'), 'true');
    p.modes[1].dispatchEvent(new Event('click'));
    assert.equal(p.cells.service.hidden, false);
    assert.equal(p.cells.type.hidden, true);
});

test('a service that needs a route requires it; a country change resets the service and the route flag; a supplier disables the custom name', async () => {
    const p = page({ mode: 'service', type: '' });
    p.type('service', 'نق');
    p.tick();
    assert.equal(p.calls[0].url.searchParams.get('country_id'), '3');
    p.calls[0].respond(200, { items: items([6, 'نقل', null, { route: true }]), page: 1, last_page: 1, total: 1 });
    await flush();
    p.combos.service.list.children[0].dispatchEvent(new Event('click'));
    assert.equal(p.byId['request-service_id'].value, '6');
    for (const cell of p.routeCells) {
        assert.equal(cell.hidden, false);
        assert.equal(cell.parts.input.required, true);
        assert.equal(cell.parts.input.disabled, false);
        cell.parts.input.value = 'Retained route';
    }
    p.type('country', 'X');
    assert.equal(p.byId['request-service_id'].value, '');
    for (const cell of p.routeCells) {
        assert.equal(cell.parts.input.required, false);
        assert.equal(cell.parts.input.disabled, true);
        assert.equal(cell.parts.input.value, 'Retained route', 'The inapplicable value is kept in memory, not posted.');
    }
    // Without a country a dependent lookup is not sent.
    p.type('service', 'نقل');
    p.tick();
    assert.equal(p.calls.length, 2, 'Only the country lookup was sent.');
    assert.equal(p.combos.service.status.textContent, 'Country first');

    p.type('supplier', 'مو');
    p.tick();
    p.calls[2].respond(200, { items: items([8, 'مورد']), page: 1, last_page: 1, total: 1 });
    await flush();
    p.byId['request-custom_supplier_name'].value = 'Retained custom name';
    p.combos.supplier.list.children[0].dispatchEvent(new Event('click'));
    assert.equal(p.byId['request-supplier_id'].value, '8');
    assert.equal(p.customCell.hidden, true);
    assert.equal(p.byId['request-custom_supplier_name'].disabled, true);
    assert.equal(p.byId['request-custom_supplier_name'].value, 'Retained custom name');
    p.type('supplier', 'م');
    assert.equal(p.byId['request-supplier_id'].value, '');
    assert.equal(p.byId['request-custom_supplier_name'].disabled, false);
});

test('V-UX3a: without a catalog supplier the other-name field is shown and required; choosing one hides, disables and un-requires it', async () => {
    const p = page();
    p.type('supplier', 'Su');
    p.tick();
    p.calls[0].respond(200, { items: items([7, 'مورد', 'Supplier']), page: 1, last_page: 1, total: 1 });
    await flush();
    p.key('supplier', 'ArrowDown');
    p.key('supplier', 'Enter');
    assert.equal(p.byId['request-supplier_id'].value, '7');
    assert.deepEqual([p.customCell.hidden, p.byId['request-custom_supplier_name'].disabled, p.byId['request-custom_supplier_name'].required], [true, true, false]);
    p.type('supplier', 'S');
    assert.equal(p.byId['request-supplier_id'].value, '');
    assert.deepEqual([p.customCell.hidden, p.byId['request-custom_supplier_name'].disabled, p.byId['request-custom_supplier_name'].required], [false, false, true]);
});

test('V-UX3a: transport services are marked in the service list and choosing one shows the required route fields', async () => {
    const p = page({ mode: 'service', type: '', route: 'Requires departure and destination' });
    p.type('service', '');
    p.tick();
    p.calls[0].respond(200, { items: items([11, 'نقل بري', 'Ground transport', { route: true }], [12, 'تصديق', 'Attestation', { route: false }]), page: 1, last_page: 1, total: 2 });
    await flush();
    const [transport, other] = p.combos.service.list.children;
    assert.equal(transport.textContent, 'نقل بريGround transportRequires departure and destination');
    assert.equal(other.textContent, 'تصديقAttestation', 'Only route services carry the marker; nothing is invented.');
    p.key('service', 'ArrowDown');
    p.key('service', 'Enter');
    for (const cell of p.routeCells) assert.deepEqual([cell.hidden, cell.parts.input.disabled, cell.parts.input.required], [false, false, true]);
});

test('supplier requirement does not leak from creation into a historical edit form', () => {
    const p = page({ requireSupplier: false });
    assert.equal(p.byId['request-custom_supplier_name'].required, false);
    assert.equal(p.byId['request-custom_supplier_name'].disabled, false);
    assert.equal(p.customCell.hidden, false);
});
