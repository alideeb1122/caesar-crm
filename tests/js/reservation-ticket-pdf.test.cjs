'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const reader = require('../../public/js/reservation-ticket-pdf.js');

const messages = { failed: 'failed', session: 'session' };
const suggestion = (field, value) => ({ field, label: field.toUpperCase(), value });

test('empty fields are ticked, different values need an explicit replacement, equal values need nothing', () => {
    const current = { pnr: '', booking_reference: '  ', passenger_name: 'MR TYPED NAME', flight_datetime: '2026-11-15T10:30' };
    const rows = reader.plan([suggestion('pnr', 'Q7K2ZD'), suggestion('booking_reference', '731905'), suggestion('passenger_name', 'MR TESTER ALPHA'),
        suggestion('flight_datetime', '2026-11-15T10:30')], (field) => current[field]);
    assert.equal(reader.plan([suggestion('flight_datetime', '2026-11-15T10:30')], () => '')[0].checked, false);
    assert.deepEqual(rows.map((row) => [row.field, row.state, row.checked]), [
        ['pnr', 'fill', true], ['booking_reference', 'fill', true], ['passenger_name', 'replace', false], ['flight_datetime', 'same', false],
    ]);
});

test('unknown fields, empty values and malformed answers are never planned', () => {
    const rows = reader.plan([suggestion('supplier_id', '7'), suggestion('total_sale_amount', '100'), suggestion('pnr', ''), { field: 'pnr', value: 5 }, null],
        () => '');
    assert.deepEqual(rows, []);
    assert.deepEqual(reader.plan('nope', () => ''), []);
});

test('answers are interpreted without ever reporting an empty success', () => {
    const ok = reader.interpret(200, { message: 'read', fields: [suggestion('pnr', 'A1B2C3')], notes: 'x' }, messages);
    assert.deepEqual([ok.message, ok.fields.length, ok.notes, ok.reminders], ['read', 1, [], []]);
    assert.equal(reader.interpret(422, { status: 'not_pdf', message: 'pdf only' }, messages).message, 'pdf only');
    assert.equal(reader.interpret(403, { message: 'forbidden' }, messages).message, 'forbidden');
    assert.equal(reader.interpret(401, { message: 'x' }, messages).message, 'session');
    for (const [status, body] of [[429, { message: 'Too Many Attempts.' }], [419, { message: 'CSRF' }], [500, null], [0, null], [200, null], [200, { fields: [] }]]) {
        assert.equal(reader.interpret(status, body, messages).message, 'failed', String(status));
    }
});

test('fill writes ticked rows only, never a control changed after the preview, and announces the change', () => {
    const events = [];
    const control = (value) => ({ value, dispatchEvent: (event) => events.push(event.type) });
    const controls = { pnr: control(''), booking_reference: control(''), passenger_name: control('MR TYPED NAME') };
    const rows = reader.plan([suggestion('pnr', 'Q7K2ZD'), suggestion('booking_reference', '731905'), suggestion('passenger_name', 'MR TESTER ALPHA')],
        (field) => controls[field].value);
    controls.booking_reference.value = '555'; // typed after the preview
    rows[2].checked = true; // explicit replacement
    const win = { Event: class { constructor(type) { this.type = type; } } };
    const filled = reader.fill(rows, (field) => controls[field], win);
    assert.deepEqual([filled.length, controls.pnr.value, controls.booking_reference.value, controls.passenger_name.value],
        [2, 'Q7K2ZD', '555', 'MR TESTER ALPHA']);
    assert.deepEqual(events, ['input', 'change', 'input', 'change']);
});

// A small attribute-selector DOM, like reservation-ticket-form.test.cjs: only what init() receives is provided.
class El {
    constructor(tag, attrs = {}, dataset = {}) {
        Object.assign(this, { tagName: tag, attrs: { ...attrs }, dataset: { ...dataset }, children: [], listeners: {}, hidden: 'hidden' in attrs, disabled: false, value: attrs.value || '', textContent: '', files: null, checked: false });
    }
    setAttribute(name, value) { this.attrs[name] = String(value); }
    getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
    appendChild(child) { this.children.push(child); return child; }
    replaceChildren() { this.children = []; this.textContent = ''; }
    addEventListener(type, listener) { (this.listeners[type] ||= []).push(listener); }
    fire(type) { return (this.listeners[type] || []).map((listener) => listener({ preventDefault() {} })); }
    dispatchEvent(event) { (this.events ||= []).push(event.type); }
    focus() { this.focused = true; }
    matches(selector) {
        const match = /^\[([\w-]+)\]$/.exec(selector);
        return Boolean(match) && match[1] in this.attrs;
    }
    all() { return this.children.flatMap((child) => [child, ...child.all()]); }
    querySelector(selector) { return this.all().find((el) => el.matches(selector)) || null; }
    text() { return [this.textContent, ...this.children.map((child) => child.text())].join(' ').trim(); }
}

function page(answer) {
    const root = new El('body');
    const add = (parent, tag, attrs, dataset) => parent.appendChild(new El(tag, attrs, dataset));
    const box = add(root, 'section', { 'data-ticket-pdf': '', hidden: '' }, {
        messageReading: 'reading', messageChoose: 'choose', messageFailed: 'failed', messageSession: 'session', messageApplied: ':count filled',
        messageAppliedNone: 'none filled', labelEmpty: 'Empty', stateFill: 'Fill', stateReplace: 'Replace', stateSame: 'Same',
    });
    const form = add(box, 'form', { 'data-ticket-pdf-form': '' });
    form.action = '/staff/reservations/tickets/pdf-suggestions?lang=en';
    const file = add(form, 'input', { 'data-ticket-pdf-file': '' });
    const button = add(form, 'button', { 'data-ticket-pdf-read': '' });
    const status = add(box, 'p', { 'data-ticket-pdf-status': '' });
    const preview = add(box, 'div', { 'data-ticket-pdf-preview': '', hidden: '' });
    const notes = add(preview, 'ul', { 'data-ticket-pdf-notes': '' });
    const rows = add(preview, 'tbody', { 'data-ticket-pdf-rows': '' });
    const reminders = add(preview, 'ul', { 'data-ticket-pdf-reminders': '' });
    const apply = add(preview, 'button', { 'data-ticket-pdf-apply': '' });
    const dismiss = add(preview, 'button', { 'data-ticket-pdf-dismiss': '' });
    const ticket = add(root, 'form', { 'data-ticket-form': '' });
    const controls = {};
    for (const [field, id] of Object.entries(reader.CONTROLS)) {
        controls[field] = add(ticket, 'input', { id });
    }
    const requests = [];
    const win = {
        Event: class { constructor(type) { this.type = type; } },
        FormData: class { constructor(source) { this.source = source; } },
        fetch: (url, init) => { requests.push({ url, init }); return Promise.resolve({ status: answer.status, json: () => Promise.resolve(answer.body) }); },
    };
    const doc = { querySelector: (s) => root.querySelector(s), getElementById: (id) => root.all().find((el) => el.attrs.id === id) || null, createElement: (tag) => new El(tag) };
    const api = reader.init(doc, win);
    return { box, form, file, button, status, preview, notes, rows, reminders, apply, dismiss, controls, requests, api };
}

test('the section appears only with the script, and reading without a file sends nothing', async () => {
    const t = page({ status: 200, body: {} });
    assert.equal(t.box.hidden, false);
    assert.equal(await t.form.fire('submit')[0], 'choose');
    assert.deepEqual([t.status.textContent, t.requests.length, t.preview.hidden], ['choose', 0, true]);
});

test('a read previews suggestions and notes, fills only what is ticked, and never submits the ticket', async () => {
    const t = page({ status: 200, body: { status: 'recognized', message: 'Suggestions', fields: [suggestion('pnr', 'ZQ-4KXQZT'), suggestion('booking_reference', '731905'),
        suggestion('passenger_name', 'Mr TESTER DELTA')], notes: [{ field: 'flight_datetime', message: 'Departure not found' }], reminders: ['Attach the PDF'] } });
    t.controls.passenger_name.value = 'MR TYPED NAME';
    t.file.files = [{ name: 'ticket.pdf' }];
    assert.equal(await t.form.fire('submit')[0], 'done');
    assert.equal(t.requests.length, 1);
    assert.deepEqual([t.requests[0].init.method, t.requests[0].init.body.source], ['POST', t.form]);
    assert.deepEqual([t.status.textContent, t.preview.hidden, t.notes.text(), t.reminders.text()], ['Suggestions', false, 'Departure not found', 'Attach the PDF']);
    assert.match(t.rows.text(), /ZQ-4KXQZT .*Empty .*Fill/);
    assert.match(t.rows.text(), /Mr TESTER DELTA MR TYPED NAME Replace/);
    // Nothing is filled until the employee applies; the typed name stays unless its replacement is ticked.
    assert.deepEqual([t.controls.pnr.value, t.controls.passenger_name.value], ['', 'MR TYPED NAME']);
    t.apply.fire('click');
    assert.deepEqual([t.controls.pnr.value, t.controls.booking_reference.value, t.controls.passenger_name.value, t.controls.flight_datetime.value],
        ['ZQ-4KXQZT', '731905', 'MR TYPED NAME', '']);
    assert.deepEqual([t.status.textContent, t.preview.hidden, t.controls.pnr.focused], ['2 filled', true, true]);
    assert.equal(t.requests.length, 1, 'applying sends nothing');
});

test('an unreadable or unknown PDF keeps every typed value and only explains why', async () => {
    const t = page({ status: 200, body: { status: 'no_text', message: 'No readable text', fields: [], notes: [], reminders: [] } });
    t.controls.pnr.value = 'TYPED1';
    t.file.files = [{ name: 'scan.pdf' }];
    await t.form.fire('submit')[0];
    assert.deepEqual([t.status.textContent, t.preview.hidden, t.controls.pnr.value], ['No readable text', true, 'TYPED1']);

    const failed = page({ status: 503, body: null });
    failed.file.files = [{ name: 'ticket.pdf' }];
    await failed.form.fire('submit')[0];
    assert.deepEqual([failed.status.textContent, failed.button.disabled], ['failed', false]);
});
