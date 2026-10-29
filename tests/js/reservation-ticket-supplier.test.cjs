'use strict';

// S-08-B: behaviour of the one-field supplier chooser on a small attribute-selector DOM. Only what initSupplier() uses is
// provided; timers are manual so the 250 ms pause is explicit, and fetch answers are resolved by each test.
const test = require('node:test');
const assert = require('node:assert/strict');
const form = require('../../public/js/reservation-ticket-form.js');

class El {
    constructor(tag, attrs = {}, dataset = {}) {
        this.tagName = tag;
        this.attrs = { ...attrs };
        this.dataset = { ...dataset };
        this.children = [];
        this.listeners = {};
        this.hidden = 'hidden' in attrs;
        this.disabled = 'disabled' in attrs;
        this.required = 'required' in attrs;
        this.value = attrs.value || '';
        this.id = attrs.id || '';
        this.className = '';
        this.textContent = '';
        this.validity = '';
    }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    removeAttribute(name) { delete this.attrs[name]; }
    getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren(...nodes) { this.children = nodes; }
    addEventListener(type, listener) { (this.listeners[type] ||= []).push(listener); }
    fire(type, props = {}) {
        const event = { ...props, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        (this.listeners[type] || []).forEach((listener) => listener(event));
        return event;
    }
    matches(selector) {
        const match = /^\[([\w-]+)\]$/.exec(selector);
        return Boolean(match) && match[1] in this.attrs;
    }
    all() { return this.children.flatMap((child) => [child, ...child.all()]); }
    querySelector(selector) { return this.all().find((el) => el.matches(selector)) || null; }
    setCustomValidity(message) { this.validity = message; }
    text() { return [this.textContent, ...this.children.map((child) => child.text())].join(''); }
}

const messages = { messageLoading: 'loading', messageEmpty: 'empty', messageShort: 'short', messageFailed: 'failed', messageSession: 'session',
    messageCount: ':shown of :total', messageChoose: 'choose from the list' };

function fixture({ chosen = null, fetch = true } = {}) {
    const picker = new El('div', { 'data-ticket-supplier': '' }, { optionsUrl: '/staff/reservations/tickets/options?lang=ar', locale: 'ar', ...messages });
    const add = (parent, tag, attrs) => parent.appendChild(new El(tag, attrs));
    const combo = add(picker, 'div', { 'data-ticket-supplier-combo': '', hidden: '' });
    const label = add(combo, 'label', { 'data-ticket-supplier-label': '', for: 'ticket-supplier-combo' });
    const input = add(combo, 'input', { 'data-ticket-supplier-input': '', id: 'ticket-supplier-combo', value: chosen ? chosen.label : '' });
    const hidden = add(combo, 'input', { 'data-ticket-supplier-id': '', disabled: '', value: chosen ? String(chosen.id) : '' });
    const live = add(combo, 'p', { 'data-ticket-supplier-live': '' });
    const list = add(combo, 'ul', { 'data-ticket-supplier-list': '', hidden: '' });
    const more = add(combo, 'button', { 'data-ticket-supplier-more': '', hidden: '' });
    const fallback = add(picker, 'div', { 'data-ticket-supplier-fallback': '' });
    const select = add(fallback, 'select', { 'data-ticket-supplier-select': '', id: 'ticket-supplier-id', required: '' });
    const calls = [];
    const timers = [];
    const win = {
        setTimeout: (fn, delay) => { timers.push({ fn, delay }); return timers.length; },
        clearTimeout: (id) => { if (timers[id - 1]) { timers[id - 1].fn = null; } },
    };
    if (fetch) {
        win.fetch = (url, init) => new Promise((resolve) => calls.push({ url, init, resolve }));
    }
    const doc = { createElement: (tag) => new El(tag) };
    const api = form.initSupplier(doc, win, picker);
    const type = (value) => { input.value = value; input.fire('input'); };
    const tick = () => { const due = timers.filter((t) => t.fn); timers.length = 0; due.forEach((t) => t.fn()); return due.map((t) => t.delay); };
    const answer = async (call, status, body) => { call.resolve({ status, json: () => Promise.resolve(body) }); await new Promise((r) => setImmediate(r)); };
    return { api, combo, label, input, hidden, live, list, more, fallback, select, calls, type, tick, answer };
}

const page = (items, extra = {}) => ({ items, page: 1, last_page: 1, total: items.length, ...extra });

test('the chooser replaces the fallback: one visible field, only the hidden ID is posted, the summary link reaches it', () => {
    const t = fixture({ chosen: { id: 7, label: 'مورد محفوظ' } });
    assert.deepEqual([t.combo.hidden, t.fallback.hidden, t.select.disabled, t.select.required, t.hidden.disabled, t.input.required], [false, true, true, false, false, true]);
    assert.deepEqual([t.input.id, t.select.id, t.label.getAttribute('for')], ['ticket-supplier-id', 'ticket-supplier-id-fallback', 'ticket-supplier-id']);
    // A server-rendered choice (failed save or correction) is kept as is.
    assert.deepEqual([t.hidden.value, t.input.value, t.input.validity], ['7', 'مورد محفوظ', '']);
});

test('without fetch the honest no-JS fallback stays in charge', () => {
    const t = fixture({ fetch: false });
    assert.equal(t.api, null);
    assert.deepEqual([t.combo.hidden, t.fallback.hidden, t.select.disabled, t.hidden.disabled], [true, false, false, true]);
});

test('one character asks for more; two characters search after a 250 ms pause and never choose by themselves', async () => {
    const t = fixture();
    t.type('م');
    assert.deepEqual([t.tick(), t.calls.length, t.live.textContent], [[], 0, 'short']);
    t.type('مورد <b>');
    assert.deepEqual(t.tick(), [250]);
    assert.equal(t.calls[0].url, '/staff/reservations/tickets/options?lang=ar&q=' + encodeURIComponent('مورد <b>') + '&page=1');
    await t.answer(t.calls[0], 200, page([{ id: 3, name_ar: '<img src=x>', name_en: 'Sky' }, { id: 4, name_ar: 'مورد ثان', name_en: null }], { total: 2 }));
    assert.equal(t.list.hidden, false);
    assert.equal(t.input.getAttribute('aria-expanded'), 'true');
    assert.equal(t.list.children.length, 2);
    // Names are text: the markup is shown literally and never parsed.
    assert.equal(t.list.children[0].children[0].textContent, '<img src=x>');
    assert.equal(t.list.children[0].getAttribute('role'), 'option');
    assert.equal(t.live.textContent, '2 of 2');
    assert.deepEqual([t.hidden.value, t.input.validity], ['', 'choose from the list']);
    // Enter with nothing highlighted keeps the list open and submits nothing.
    assert.equal(t.input.fire('keydown', { key: 'Enter' }).defaultPrevented, true);
    assert.equal(t.hidden.value, '');
});

test('arrow keys highlight and Enter chooses; typing again clears the chosen ID at once', async () => {
    const t = fixture();
    t.type('Sky');
    t.tick();
    await t.answer(t.calls[0], 200, page([{ id: 3, name_ar: 'سكاي', name_en: 'Sky' }, { id: 4, name_ar: 'سكاي ٢', name_en: 'Sky 2' }]));
    t.input.fire('keydown', { key: 'ArrowUp' });
    assert.equal(t.input.getAttribute('aria-activedescendant'), 'ticket-supplier-option-1');
    t.input.fire('keydown', { key: 'Escape' });
    assert(t.list.children.every((option) => !option.className.endsWith(' active')));
    t.input.fire('keydown', { key: 'ArrowDown' });
    t.input.fire('keydown', { key: 'ArrowDown' });
    t.input.fire('keydown', { key: 'ArrowUp' });
    assert.equal(t.input.getAttribute('aria-activedescendant'), 'ticket-supplier-option-0');
    assert.equal(t.input.fire('keydown', { key: 'Enter' }).defaultPrevented, true);
    assert.deepEqual([t.hidden.value, t.input.value, t.list.hidden, t.input.getAttribute('aria-expanded'), t.input.validity], ['3', 'سكاي', true, 'false', '']);
    t.type('سكاي x');
    assert.deepEqual([t.hidden.value, t.input.validity], ['', 'choose from the list']);
});

test('a click chooses; Escape closes the list without choosing', async () => {
    const t = fixture();
    t.type('Sky');
    t.tick();
    await t.answer(t.calls[0], 200, page([{ id: 5, name_ar: 'سكاي', name_en: 'Sky' }]));
    assert.equal(t.input.fire('keydown', { key: 'Escape' }).defaultPrevented, true);
    assert.deepEqual([t.list.hidden, t.hidden.value], [true, '']);
    t.input.fire('keydown', { key: 'ArrowDown' });
    assert.equal(t.list.hidden, false);
    assert.equal(t.list.children[0].fire('mousedown').defaultPrevented, true, 'the input keeps focus');
    t.list.children[0].fire('click');
    assert.deepEqual([t.hidden.value, t.input.value], ['5', 'سكاي']);
});

test('a newer search aborts the older request and its late answer never shows', async () => {
    const t = fixture();
    t.type('first');
    t.tick();
    t.type('second');
    assert.equal(t.calls[0].init.signal.aborted, true, 'typing again cancels the request in flight');
    t.tick();
    await t.answer(t.calls[1], 200, page([{ id: 2, name_ar: 'ثاني' }]));
    await t.answer(t.calls[0], 200, page([{ id: 1, name_ar: 'أول' }]));
    assert.deepEqual(t.list.children.map((li) => li.children[0].textContent), ['ثاني']);
    // Clearing the text drops the list and any pending search.
    t.type('');
    assert.deepEqual([t.list.children.length, t.list.hidden, t.tick(), t.live.textContent], [0, true, [], '']);
});

test('more results append the next page of the same search', async () => {
    const t = fixture();
    t.type('Paging');
    t.tick();
    await t.answer(t.calls[0], 200, page([{ id: 1, name_ar: 'أ' }], { last_page: 2, total: 2 }));
    assert.equal(t.more.hidden, false);
    t.more.fire('click');
    assert.equal(t.calls[1].url, '/staff/reservations/tickets/options?lang=ar&q=Paging&page=2');
    await t.answer(t.calls[1], 200, page([{ id: 2, name_ar: 'ب' }], { page: 2, last_page: 2, total: 2 }));
    assert.deepEqual([t.list.children.length, t.more.hidden, t.live.textContent], [2, true, '2 of 2']);
});

test('failures and expired sessions are explicit, never an empty success or a choice', async () => {
    const t = fixture();
    t.type('ab');
    t.tick();
    await t.answer(t.calls[0], 503, { message: 'x' });
    assert.deepEqual([t.live.textContent, t.list.children.length, t.hidden.value], ['failed', 0, '']);
    t.type('abc');
    t.tick();
    await t.answer(t.calls[1], 401, { message: 'x' });
    assert.equal(t.live.textContent, 'session');
    t.type('abcd');
    t.tick();
    await t.answer(t.calls[2], 200, page([]));
    assert.deepEqual([t.live.textContent, t.list.hidden], ['empty', true]);
});
