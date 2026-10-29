'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const form = require('../../public/js/reservation-ticket-form.js');

const messages = { loading: 'loading', empty: 'empty', short: 'short', failed: 'failed', results: ':count found', session: 'session' };

function harness(fetch) {
    const state = { status: [], rendered: [] };
    const lookup = form.createLookup({
        url: '/staff/reservations/tickets/options?lang=ar', fetch, messages,
        status: (text) => state.status.push(text),
        render: (items) => state.rendered.push(items),
    });
    return { lookup, state };
}

function reply(status, body) {
    return Promise.resolve({ status, json: () => Promise.resolve(body) });
}

test('optional groups follow customer type and payment independently', () => {
    assert.deepEqual(form.visibility('cash_customer', 'cash_payment'), { agent: false, cash: true });
    assert.deepEqual(form.visibility('agent_representative', 'installment'), { agent: true, cash: false });
    assert.deepEqual(form.visibility('agent_representative', 'cash_payment'), { agent: true, cash: true });
    assert.deepEqual(form.visibility('', ''), { agent: false, cash: false });
});

test('one character asks for more without a request', async () => {
    let calls = 0;
    const { lookup, state } = harness(() => { calls += 1; return reply(200, { items: [] }); });
    assert.equal(await lookup(' م '), 'short');
    assert.equal(calls, 0);
    assert.deepEqual(state.status, ['short']);
});

test('results are rendered with an encoded query and announced', async () => {
    const urls = [];
    const { lookup, state } = harness((url) => { urls.push(url); return reply(200, { items: [{ id: 3, name_ar: 'مورد', name_en: null }] }); });
    assert.equal(await lookup('مورد & co'), 'ok');
    assert.equal(urls[0], '/staff/reservations/tickets/options?lang=ar&q=' + encodeURIComponent('مورد & co') + '&page=1');
    assert.deepEqual(state.rendered, [[{ id: 3, name_ar: 'مورد', name_en: null }]]);
    assert.deepEqual(state.status, ['loading', '1 found']);
});

test('a stale answer never replaces a newer one and the older request is aborted', async () => {
    const pending = [];
    const signals = [];
    const { lookup, state } = harness((url, init) => {
        signals.push(init.signal);
        return new Promise((resolve) => pending.push(resolve));
    });
    const first = lookup('first');
    const second = lookup('second');
    assert.equal(signals[0].aborted, true);
    pending[1]({ status: 200, json: () => Promise.resolve({ items: [{ id: 2, name_ar: 'ثاني' }] }) });
    pending[0]({ status: 200, json: () => Promise.resolve({ items: [{ id: 1, name_ar: 'أول' }] }) });
    assert.equal(await second, 'ok');
    assert.equal(await first, 'stale');
    assert.deepEqual(state.rendered, [[{ id: 2, name_ar: 'ثاني' }]]);
});

test('failures and expired sessions are explicit, never an empty success', async () => {
    assert.equal(await harness(() => reply(503, { message: 'x' })).lookup('ab'), 'failed');
    assert.equal(await harness(() => reply(401, { message: 'x' })).lookup('ab'), 'session');
    assert.equal(await harness(() => Promise.reject(new TypeError('network'))).lookup('ab'), 'failed');
    const empty = harness(() => reply(200, { items: [] }));
    assert.equal(await empty.lookup(''), 'ok');
    assert.deepEqual(empty.state.status, ['loading', 'empty']);
});

test('paging requests page two with the same search and announces only the latest page', async () => {
    const urls = [], pages = [];
    const lookup = form.createLookup({ url: '/o', messages, status() {}, render() {}, pages: (body) => pages.push(body),
        fetch: (url) => { urls.push(url); return reply(200, { items: [{id: 26, name_ar: 'مورد'}], page: 2, last_page: 2, total: 30 }); } });
    assert.equal(await lookup('same', 2), 'ok');
    assert.equal(urls[0], '/o?q=same&page=2');
    assert.equal(pages[0], null, 'navigation disabled while loading');
    assert.equal(pages[1].page, 2);
});

// S-08-B replaced the result <select> (and renderOptions) with the one-field chooser; its text-only rendering, choice
// and staleness are covered in reservation-ticket-supplier.test.cjs.
test('message templates replace named values only', () => {
    assert.equal(form.format(':count file(s)', { count: 3 }), '3 file(s)');
    assert.equal(form.format(':shown of :total', { shown: 2 }), '2 of :total');
});

test('cancel makes a pending answer stale and aborts it', async () => {
    let resolve;
    const signals = [];
    const { lookup, state } = harness((url, init) => { signals.push(init.signal); return new Promise((r) => { resolve = r; }); });
    const pending = lookup('pending');
    lookup.cancel();
    assert.equal(signals[0].aborted, true);
    resolve({ status: 200, json: () => Promise.resolve({ items: [{ id: 1, name_ar: 'أول' }] }) });
    assert.equal(await pending, 'stale');
    assert.deepEqual(state.rendered, []);
});

// Behaviour of init() on a small attribute-selector DOM: native required/disabled flags, repeated file batches and the
// back/forward-cache submit reset. Only what init() receives is provided.
class El {
    constructor(tag, attrs = {}, dataset = {}) {
        this.tagName = tag;
        this.attrs = { ...attrs };
        this.dataset = { ...dataset };
        this.children = [];
        this.listeners = {};
        this.hidden = 'hidden' in attrs;
        this.disabled = false;
        this.required = 'required' in attrs;
        this.value = attrs.value || '';
        this.files = null;
        this.textContent = '';
        this.validity = '';
        this.childNodes = [];
    }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    removeAttribute(name) { delete this.attrs[name]; }
    getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
    appendChild(child) { this.children.push(child); return child; }
    removeChild(child) { this.children = this.children.filter((c) => c !== child); }
    addEventListener(type, listener) { (this.listeners[type] ||= []).push(listener); }
    fire(type) {
        const event = { defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        (this.listeners[type] || []).forEach((listener) => listener(event));
        return event;
    }
    matches(selector) {
        const match = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(selector);
        return Boolean(match) && match[1] in this.attrs && (match[2] === undefined || this.attrs[match[1]] === match[2]);
    }
    all() { return this.children.flatMap((child) => [child, ...child.all()]); }
    querySelector(selector) { return this.all().find((el) => el.matches(selector)) || null; }
    querySelectorAll(selector) { return this.all().filter((el) => el.matches(selector)); }
    setCustomValidity(message) { this.validity = message; }
    focus() {}
    replaceChildren(...nodes) { this.childNodes = nodes; this.textContent = ''; }
}

function node(label) { return { label, cloneNode() { return node(label); } }; }

function fixture(retained = 0) {
    const root = new El('body');
    const add = (parent, tag, attrs, dataset) => parent.appendChild(new El(tag, attrs, dataset));
    const f = add(root, 'form', { 'data-ticket-form': '' }, { saving: 'Saving' });
    const customer = add(f, 'select', { 'data-ticket-customer-type': '' });
    const payment = add(f, 'select', { 'data-ticket-payment-status': '' });
    const group = (name, attrs = {}) => {
        const wrapper = add(f, 'div', { 'data-ticket-when': name });
        return { wrapper, control: add(wrapper, 'input', { 'data-ticket-control': '', ...attrs }) };
    };
    const groups = { customer: group('customer_name'), agent: group('agent'), cash: group('cash') };
    const picker = add(f, 'div', { 'data-ticket-supplier': '' }, { optionsUrl: '/o', locale: 'ar' });
    const combo = add(picker, 'div', { 'data-ticket-supplier-combo': '', hidden: '' });
    ['data-ticket-supplier-label', 'data-ticket-supplier-input', 'data-ticket-supplier-id', 'data-ticket-supplier-list', 'data-ticket-supplier-live', 'data-ticket-supplier-more']
        .forEach((a) => add(combo, 'p', { [a]: '' }));
    const fallback = add(picker, 'div', { 'data-ticket-supplier-fallback': '' });
    add(fallback, 'select', { 'data-ticket-supplier-select': '', required: '' });
    const box = add(f, 'div', { 'data-ticket-batches': '' }, { max: '10', messageSelected: ':count selected', messageTooMany: 'too many', labelBatch: 'Batch :number', labelRemove: 'Remove :number' });
    const batch = add(box, 'div', { 'data-ticket-batch': '' });
    const first = add(batch, 'input', { 'data-ticket-files': '', required: '' });
    const addButton = add(f, 'button', { 'data-ticket-add-files': '', hidden: '' });
    const status = add(f, 'p', { 'data-ticket-files-status': '' });
    const kept = Array.from({ length: retained }, () => add(f, 'input', { 'data-ticket-retained': '' }));
    const submit = add(f, 'button', { 'data-ticket-submit': '' });
    submit.childNodes = [node('icon'), node('Save ticket')];
    const doc = {
        querySelector: (s) => root.querySelector(s),
        getElementById: () => null,
        createElement: (tag) => new El(tag),
    };
    const win = new El('window');
    Object.assign(win, { fetch: () => Promise.reject(new Error('unused')), setTimeout: () => 0, clearTimeout() {} });
    const api = form.init(doc, win);
    return { f, customer, payment, groups, box, first, addButton, status, submit, win, api, kept };
}

const flags = (g) => [g.wrapper.hidden, g.control.disabled, g.control.required];

test('party controls get native hidden, disabled and required flags and keep their drafts', () => {
    const t = fixture();
    assert.deepEqual([flags(t.groups.agent), flags(t.groups.cash), flags(t.groups.customer)], [[true, true, false], [true, true, false], [false, false, false]]);

    t.customer.value = 'agent_representative';
    t.payment.value = 'cash_payment';
    t.customer.fire('change');
    t.groups.agent.control.value = 'وكالة';
    t.groups.cash.control.value = 'erbil';
    assert.deepEqual([flags(t.groups.agent), flags(t.groups.cash), flags(t.groups.customer)], [[false, false, true], [false, false, true], [false, false, false]]);

    t.customer.value = 'cash_customer';
    t.payment.value = 'installment';
    t.payment.fire('change');
    assert.deepEqual([flags(t.groups.agent), flags(t.groups.cash), flags(t.groups.customer)], [[true, true, false], [true, true, false], [false, false, true]]);

    t.customer.value = 'agent_representative';
    t.payment.value = 'cash_payment';
    t.payment.fire('change');
    assert.deepEqual([t.groups.agent.control.value, t.groups.cash.control.value, t.groups.agent.control.required], ['وكالة', 'erbil', true]);
});

test('repeated native batches share one count, limit and requiredness without touching file lists', () => {
    const t = fixture();
    assert.equal(t.addButton.hidden, false);
    assert.equal(t.first.required, true);

    t.addButton.fire('click');
    const inputs = () => t.box.querySelectorAll('[data-ticket-files]');
    assert.equal(inputs().length, 2);
    const second = inputs()[1];
    assert.deepEqual([second.name, second.multiple, second.type], ['attachments[]', true, 'file']);

    second.files = [1, 2];
    second.fire('change');
    assert.equal(t.first.required, false, 'An empty first batch must not block files in a later batch.');
    assert.equal(t.status.textContent, '2 selected');

    t.first.files = new Array(9).fill(0);
    t.first.fire('change');
    assert.equal(t.status.textContent, 'too many');
    assert.equal(second.validity, 'too many');

    // Removing the first batch keeps the later one alive with its own files.
    t.box.children[0].querySelector('[data-ticket-remove-batch]').fire('click');
    assert.deepEqual([inputs().length, inputs()[0], second.validity, t.status.textContent], [1, second, '', '2 selected']);

    // The last batch is cleared, not removed, and becomes required again.
    t.box.children[0].querySelector('[data-ticket-remove-batch]').fire('click');
    second.files = [];
    t.api.refreshFiles();
    assert.deepEqual([inputs().length, second.value, second.required], [1, '', true]);
});

test('a correction counts kept saved files with new uploads; removing every saved file requires an upload', () => {
    const t = fixture(2);
    assert.deepEqual([t.first.required, t.status.textContent], [false, '2 selected']);
    t.first.files = new Array(8).fill(0);
    t.first.fire('change');
    assert.deepEqual([t.first.validity, t.status.textContent], ['', '10 selected']);
    t.first.files = new Array(9).fill(0);
    t.first.fire('change');
    assert.equal(t.first.validity, 'too many');
    t.kept[0].checked = true;
    t.kept[0].fire('change');
    assert.deepEqual([t.first.validity, t.status.textContent], ['', '10 selected']);
    t.first.files = [];
    t.kept[1].checked = true;
    t.kept[1].fire('change');
    assert.deepEqual([t.first.required, t.status.textContent], [true, '']);
});

test('double submit is blocked until a back/forward restore resets the button', () => {
    const t = fixture();
    assert.equal(t.f.fire('submit').defaultPrevented, false);
    assert.deepEqual([t.f.dataset.submitting, t.submit.getAttribute('aria-disabled'), t.submit.textContent], ['1', 'true', 'Saving']);
    assert.equal(t.f.fire('submit').defaultPrevented, true);

    t.win.fire('pageshow');
    assert.deepEqual([t.f.dataset.submitting, t.submit.getAttribute('aria-disabled'), t.submit.childNodes.map((n) => n.label)], [undefined, null, ['icon', 'Save ticket']]);
    assert.equal(t.f.fire('submit').defaultPrevented, false);
});
