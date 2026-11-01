const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

function load() {
    const window = {};
    runInNewContext(readFileSync(join(__dirname, '../../public/js/attendance.js'), 'utf8'), { window });
    return window.CaesarAttendance;
}

const KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
const OUT = { key: KEY, payload: { session_id: '41', version: '1', type: 'regular' } };
const TEXTS = { sending: 'جارٍ الإرسال', outcome_unknown: 'نتيجة غير معروفة', not_found_yet: 'لم يُسجَّل بعد', checking: 'checking', check_failed: 'check failed',
    session_ended: 'session ended', expired: 'expired', throttled: 'throttled', storage_unavailable: 'storage unavailable', recovered: 'recovered', recorded: 'recorded' };

function memoryStorage(initial = {}) {
    const data = { ...initial };
    return { data, getItem: key => (key in data ? data[key] : null), setItem: (key, value) => { data[key] = String(value); }, removeItem: key => { delete data[key]; } };
}

function recordingView() {
    const log = { message: null, pending: null, login: false, locked: false, busy: false, live: '', refresh: false };
    return {
        log,
        message(text) { log.message = text; }, clearMessage() { log.message = null; }, refresh(on) { log.refresh = on; },
        pending(text, login) { log.pending = text; log.login = login; }, clearPending() { log.pending = null; log.login = false; },
        busy(on) { log.busy = on; }, lock(on) { log.locked = on; }, live(text) { log.live = text; },
    };
}

function json(status, body) {
    return { status, json: async () => body };
}

function setup({ storage = memoryStorage(), account = '7', fetch, texts = TEXTS } = {}) {
    const api = load();
    const calls = [];
    const view = recordingView();
    let reloads = 0;
    const clock = api.createClock({
        storage, account, texts, view, urls: { clock_in: '/staff/attendance/clock-in?lang=ar', clock_out: '/staff/attendance/clock-out?lang=ar' },
        attemptUrl: '/staff/attendance/attempt?lang=ar', token: () => 'csrf-token',
        fetch: (url, init) => { calls.push({ url, init }); return fetch(url, init, calls.length); },
        reload: () => { reloads++; }, setTimer: () => 1, clearTimer: () => {}, makeAbort: () => null,
    });
    return { api, clock, calls, view, storage, reloads: () => reloads };
}

// The complete AttendanceClock result of the pending clock out: frozen movement, separate current session, replay flag.
const RESULT = { event: { id: 9, event_type: 'clock_out', session_type: 'regular', work_date: '2026-09-30', occurred_at_utc: '2026-09-30 20:27:40.123456' },
    session: { id: 41, status: 'completed', version: 2 }, replayed: false };
const done = json(200, { message: 'ok', ...RESULT });

test('the fixed intent is stored for this account before the request is sent', async () => {
    const storage = memoryStorage();
    let storedAtFetch = null;
    const { clock, calls, view } = setup({ storage, fetch: () => { storedAtFetch = storage.data['caesar.attendance.pending.7']; return new Promise(() => {}); } });
    assert.equal(clock.begin('clock_out', OUT), 'sent');
    const stored = JSON.parse(storedAtFetch);
    assert.deepEqual(stored, { account: '7', command: 'clock_out', key: KEY, payload: OUT.payload });
    assert.equal(calls[0].url, '/staff/attendance/clock-out?lang=ar');
    assert.equal(calls[0].init.method, 'POST');
    assert.equal(calls[0].init.credentials, 'same-origin');
    assert.equal(calls[0].init.headers['X-CSRF-TOKEN'], 'csrf-token');
    assert.equal(calls[0].init.body, `session_id=41&version=1&type=regular&idempotency_key=${KEY}`);
    assert.equal(view.log.locked, true);
    assert.equal(clock.begin('clock_in', { key: 'b'.repeat(32), payload: { type: 'overtime' } }), 'blocked', 'no second command while one is pending');
    assert.equal(calls.length, 1);
});

test('unknown results keep the same pending intent; retry resends exactly the same body', async () => {
    const answers = [
        () => Promise.reject(new TypeError('offline')),
        () => Promise.resolve({ status: 200, json: async () => { throw new SyntaxError('<html>'); } }),
        () => Promise.resolve(json(500, { message: 'x' })),
        () => Promise.resolve(json(400, null)),
        () => Promise.resolve(json(503, { message: 'unknown', unknown: true })),
        () => Promise.resolve(json(200, { message: 'looks fine but has no event' })),
    ];
    const { clock, calls, view, storage } = setup({ fetch: (url, init, n) => answers[n - 1]() });
    clock.begin('clock_out', OUT);
    assert.equal(await clock.sending, 'unknown');
    assert.equal(view.log.pending, TEXTS.outcome_unknown);
    for (let i = 1; i < answers.length; i++) {
        assert.equal(await clock.retry(), 'unknown');
    }
    assert.equal(new Set(calls.map(call => call.init.body)).size, 1, 'every retry uses the same key and payload');
    assert.equal(new Set(calls.map(call => call.url)).size, 1);
    assert.ok(storage.data['caesar.attendance.pending.7']);
    assert.equal(view.log.locked, true);
    assert.equal(view.log.message, null, 'an unknown result is never shown as a refusal or success');
});

test('session end, page expiry and throttling keep the attempt pending; only the session end offers sign in', async () => {
    for (const [status, text, login] of [[401, TEXTS.session_ended, true], [419, TEXTS.expired, false], [429, TEXTS.throttled, false]]) {
        const { clock, view, storage } = setup({ fetch: () => Promise.resolve(json(status, { message: 'x' })) });
        clock.begin('clock_out', OUT);
        await clock.sending;
        assert.equal(view.log.pending, text);
        assert.equal(view.log.login, login);
        assert.ok(storage.data['caesar.attendance.pending.7']);
    }
});

test('an absent attempt is not proof: the key is kept and retry still sends the original', async () => {
    const answers = [json(503, {}), json(200, { outcome: null }), done];
    const { clock, calls, view, storage, reloads } = setup({ fetch: (url, init, n) => Promise.resolve(answers[n - 1]) });
    clock.begin('clock_out', OUT);
    await clock.sending;
    assert.equal(await clock.check(), 'absent');
    assert.equal(calls[1].url, `/staff/attendance/attempt?lang=ar&command=clock_out&key=${KEY}`);
    assert.equal(calls[1].init.method, 'GET');
    assert.equal(view.log.pending, TEXTS.not_found_yet);
    assert.ok(storage.data['caesar.attendance.pending.7']);
    assert.equal(await clock.retry(), 'done');
    assert.equal(calls[2].init.body, calls[0].init.body);
    assert.equal(storage.data['caesar.attendance.pending.7'], undefined);
    assert.equal(reloads(), 1, 'state is refreshed from the server');
});

test('a found attempt resolves the pending intent and refreshes; a definite refusal clears it with the server text', async () => {
    const found = setup({ fetch: (url, init, n) => Promise.resolve(n === 1 ? json(504, null) : json(200, { outcome: { ...RESULT, replayed: true } })) });
    found.clock.begin('clock_out', OUT);
    await found.clock.sending;
    assert.equal(await found.clock.check(), 'done');
    assert.equal(found.reloads(), 1);
    assert.equal(found.clock.pending(), null);

    const refused = setup({ fetch: () => Promise.resolve(json(422, { message: 'لم تعد هذه الجلسة مفتوحة', refused: true })) });
    refused.clock.begin('clock_out', OUT);
    assert.equal(await refused.clock.sending, 'refused');
    assert.equal(refused.view.log.message, 'لم تعد هذه الجلسة مفتوحة');
    // The panel may now be stale (e.g. auto closed): commands stay locked and a server-state reload is offered.
    assert.equal(refused.view.log.locked, true);
    assert.equal(refused.view.log.refresh, true);
    assert.equal(refused.storage.data['caesar.attendance.pending.7'], undefined);
    assert.equal(refused.reloads(), 0);

    const conflict = setup({ fetch: () => Promise.resolve(json(422, { message: 'conflict', refused: true, field: 'idempotency_key' })) });
    conflict.clock.begin('clock_out', OUT);
    assert.equal(await conflict.clock.sending, 'unknown', 'a key conflict is not proof the intent failed');
    assert.ok(conflict.storage.data['caesar.attendance.pending.7']);
});

test('a 200 without the complete matching core result never clears the key or reloads', async () => {
    const event = RESULT.event;
    const broken = [
        { event: {}, session: {}, replayed: false },
        { ...RESULT, replayed: 'no' },
        { ...RESULT, event: { ...event, occurred_at_utc: undefined } },
        { ...RESULT, event: { ...event, occurred_at_utc: '2026-09-30T20:27:40' } },
        { ...RESULT, event: { ...event, session_type: 'overtime' } },
        { ...RESULT, event: { ...event, event_type: 'clock_in' } },
        { ...RESULT, event: { ...event, id: '9' } },
        { ...RESULT, session: { id: 42, status: 'completed', version: 2 } },
        { ...RESULT, session: { id: 41, status: 'completed', version: 1 } },
        { ...RESULT, session: { id: 41, status: 'done', version: 2 } },
    ];
    for (const body of broken) {
        const { clock, storage, reloads, view } = setup({ fetch: (url, init, n) => Promise.resolve(n === 1 ? json(200, body) : json(200, { outcome: body })) });
        clock.begin('clock_out', OUT);
        assert.equal(await clock.sending, 'unknown', JSON.stringify(body));
        assert.equal(await clock.check(), 'unknown', 'the attempt lookup is validated the same way');
        assert.ok(storage.data['caesar.attendance.pending.7']);
        assert.equal(reloads(), 0);
        assert.equal(view.log.pending, TEXTS.check_failed);
    }
    const { validResult } = load();
    const opened = { event: { id: 3, event_type: 'clock_in', session_type: 'overtime', work_date: '2026-09-30', occurred_at_utc: '2026-09-30 20:27:10' }, session: { id: 7, status: 'open', version: 1 }, replayed: true };
    assert.equal(validResult(opened, { command: 'clock_in', payload: { type: 'overtime' } }), true);
    assert.equal(validResult(opened, { command: 'clock_in', payload: { type: 'regular' } }), false);
});

test('a pending intent survives reload for the same account only; another account never replays it', async () => {
    const record = JSON.stringify({ account: '7', command: 'clock_out', key: KEY, payload: OUT.payload });
    const storage = memoryStorage({ 'caesar.attendance.pending.7': record });
    const same = setup({ storage, fetch: () => Promise.resolve(done) });
    assert.equal(same.clock.recover(), 'pending');
    assert.equal(same.view.log.pending, TEXTS.recovered);
    assert.equal(same.view.log.locked, true);
    assert.equal(same.calls.length, 0, 'recovery never sends by itself');

    const other = setup({ storage, account: '8', fetch: () => Promise.resolve(done) });
    assert.equal(other.clock.recover(), 'ready');
    assert.equal(other.clock.pending(), null);
    assert.equal(await other.clock.retry(), null);
    assert.equal(other.calls.length, 0);
    assert.equal(storage.data['caesar.attendance.pending.7'], record, 'the first account keeps its own attempt');

    const forged = memoryStorage({ 'caesar.attendance.pending.8': JSON.stringify({ account: '7', command: 'clock_out', key: KEY, payload: OUT.payload }) });
    assert.equal(setup({ storage: forged, account: '8', fetch: () => Promise.resolve(done) }).clock.recover(), 'ready');
});

test('unavailable storage is explicit and falls back to the native form, never to an untracked fetch', () => {
    const broken = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('quota'); }, removeItem() {} };
    const { clock, calls, view } = setup({ storage: broken, fetch: () => Promise.resolve(done) });
    assert.equal(clock.recover(), 'native');
    assert.equal(view.log.message, TEXTS.storage_unavailable);
    const writeOnlyBroken = { getItem: () => null, setItem() { throw new Error('quota'); }, removeItem() {} };
    const second = setup({ storage: writeOnlyBroken, fetch: () => Promise.resolve(done) });
    assert.equal(second.clock.recover(), 'ready');
    assert.equal(second.clock.begin('clock_out', OUT), 'native');
    assert.equal(second.calls.length + calls.length, 0);
});

test('a late answer after leaving the page is ignored', async () => {
    let resolve;
    const { clock, view, storage, reloads } = setup({ fetch: () => new Promise(done => { resolve = done; }) });
    clock.begin('clock_out', OUT);
    clock.cancel();
    resolve(done);
    assert.equal(await clock.sending, 'stale');
    assert.equal(reloads(), 0);
    assert.equal(view.log.pending, TEXTS.recovered);
    assert.equal(view.log.busy, false, 'a restored page keeps recovery controls usable');
    assert.ok(storage.data['caesar.attendance.pending.7'], 'the intent stays until the server confirms it');
});

test('server and stored text is inserted as text only, in either language', () => {
    const api = load();
    const nodes = {};
    const element = () => ({ hidden: true, disabled: false, textContent: '', addEventListener() {}, setAttribute() {}, set innerHTML(value) { throw new Error('innerHTML must not be used'); } });
    const panel = {
        dataset: { account: '7', texts: JSON.stringify({ recovered: '<img src=x onerror=alert(1)>' }), attemptUrl: '/a', clockInUrl: '/i', clockOutUrl: '/o', csrf: 't' },
        querySelector: selector => (nodes[selector] ??= element()), querySelectorAll: () => [], setAttribute() {},
    };
    const storage = memoryStorage({ 'caesar.attendance.pending.7': JSON.stringify({ account: '7', command: 'clock_in', key: KEY, payload: { type: 'regular' } }) });
    const doc = { querySelector: selector => (selector === '[data-attendance-clock]' ? panel : null) };
    const win = { sessionStorage: storage, fetch: () => Promise.resolve(done), location: { reload() {} }, setTimeout() {}, clearTimeout() {}, setInterval() {}, clearInterval() {}, addEventListener() {} };
    api.mount(doc, win);
    assert.equal(nodes['[data-attendance-pending-text]'].textContent, '<img src=x onerror=alert(1)>');
    assert.equal(nodes['[data-attendance-pending]'].hidden, false);
});

test('elapsed time is advisory arithmetic on explicit UTC server instants, independent of the device time zone', () => {
    const { elapsedText, utcMillis } = load();
    assert.equal(utcMillis('2026-09-30 20:27:10.123456'), Date.UTC(2026, 8, 30, 20, 27, 10));
    assert.equal(elapsedText(':hours h :minutes min', '2026-09-30 20:27:10.000000', '2026-09-30 22:30:10.000000', 60000), '2 h 04 min');
    assert.equal(elapsedText(':hours س :minutes د', '2026-09-30 20:27:10.000000', 'invalid', 0), '');
});

class El {
    constructor() { Object.assign(this, { children: [], attributes: {}, listeners: {}, hidden: false, disabled: false, textContent: '', id: '', className: '', value: '', dataset: {} }); }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    removeAttribute(name) { delete this.attributes[name]; }
    addEventListener(type, listener) { (this.listeners[type] ??= []).push(listener); }
    fire(type, key) { const event = { key, prevented: false, preventDefault() { this.prevented = true; } }; (this.listeners[type] || []).forEach(listener => listener(event)); return event; }
    replaceChildren() { this.children = []; }
    appendChild(child) { this.children.push(child); }
    set innerHTML(value) { throw new Error('innerHTML must not be used'); }
}

function person() {
    const parts = { input: new El(), hidden: new El(), list: new El(), live: new El(), label: new El() };
    parts.hidden.value = '';
    const combo = new El();
    combo.hidden = true;
    combo.querySelector = selector => ({ '[data-attendance-person-input]': parts.input, '[data-attendance-person-id]': parts.hidden, '[data-attendance-person-list]': parts.list,
        '[data-attendance-person-live]': parts.live, label: parts.label })[selector];
    const fallback = new El();
    fallback.id = 'attendance-user';
    const box = new El();
    box.dataset = { optionsUrl: '/staff/attendance/options?lang=en', messageShort: 'short', messageLoading: 'loading', messageEmpty: 'empty', messageFailed: 'failed', messageSession: 'session', messageResults: ':count found' };
    box.querySelector = selector => ({ '[data-attendance-person-combo]': combo, '[data-attendance-person-fallback]': fallback })[selector];
    const timers = [];
    const requests = [];
    const aborted = [];
    const win = {
        fetch: (url, init) => new Promise(resolve => requests.push({ url, init, resolve })),
        setTimeout: callback => timers.push(callback), clearTimeout: () => {},
        AbortController: class { constructor() { this.signal = {}; } abort() { aborted.push(this); } },
    };
    const picker = load().mountPerson({ createElement: () => new El() }, win, box);
    const type = text => { parts.input.value = text; parts.input.fire('input'); };
    const flush = () => new Promise(resolve => setImmediate(resolve));
    return { picker, parts, combo, fallback, timers, requests, aborted, type, flush };
}

test('one combobox replaces the fallback search and radios; it searches from 2 characters and only explicit choice sets the ID', async () => {
    const { parts, combo, fallback, timers, requests, type, flush } = person();
    assert.deepEqual([combo.hidden, fallback.hidden, fallback.disabled, parts.hidden.disabled, parts.input.id], [false, true, true, false, 'attendance-user']);
    type('A');
    assert.equal(parts.live.textContent, 'short');
    assert.equal(timers.length, 0);
    type('Al');
    timers.shift()();
    assert.equal(requests[0].url, '/staff/attendance/options?lang=en&q=Al');
    assert.equal(combo.attributes['aria-busy'], 'true');
    type('A');
    assert.equal(combo.attributes['aria-busy'], 'false', 'cancelling a lookup clears its loading state');
    type('Al');
    timers.shift()();
    assert.equal(requests[0].init.credentials, 'same-origin');
    requests[1].resolve(json(200, { items: [{ id: 5, label: '<img src=x> · S-5' }, { id: 6, label: 'Ali · S-6' }] }));
    await flush();
    assert.equal(parts.list.children.length, 2);
    assert.equal(parts.list.children[0].textContent, '<img src=x> · S-5');
    assert.equal(parts.input.attributes['aria-expanded'], 'true');
    assert.equal(parts.hidden.value, '', 'a list never chooses by itself');
    parts.input.fire('keydown', 'ArrowDown');
    parts.input.fire('keydown', 'ArrowDown');
    assert.equal(parts.input.attributes['aria-activedescendant'], 'attendance-user-option-1');
    assert.equal(parts.input.fire('keydown', 'Enter').prevented, true);
    assert.deepEqual([parts.hidden.value, parts.input.value, parts.list.hidden], ['6', 'Ali · S-6', true]);
    // Editing the text drops the chosen person at once.
    type('Ali ·');
    assert.equal(parts.hidden.value, '');
});

test('the combobox aborts stale searches, reports failures and closes on Escape', async () => {
    const { parts, timers, requests, aborted, type, flush } = person();
    type('Al');
    timers.shift()();
    type('Ali');
    timers.shift()();
    assert.equal(aborted.length >= 1, true);
    requests[1].resolve(json(200, { items: [{ id: 6, label: 'Ali · S-6' }] }));
    await flush();
    requests[0].resolve(json(200, { items: [{ id: 5, label: 'Old · S-5' }, { id: 7, label: 'Old · S-7' }] }));
    await flush();
    assert.deepEqual(parts.list.children.map(option => option.textContent), ['Ali · S-6']);
    assert.equal(parts.input.fire('keydown', 'Escape').prevented, true);
    assert.equal(parts.list.hidden, true);
    type('Bo');
    timers.shift()();
    requests[2].resolve(json(503, { message: 'x' }));
    await flush();
    assert.equal(parts.live.textContent, 'failed');
    type('Bob');
    timers.shift()();
    requests[3].resolve(json(200, { items: [{ id: 'x', label: 1 }] }));
    await flush();
    assert.equal(parts.live.textContent, 'failed', 'a malformed list is a failure, not an empty result');
    type('Bobb');
    timers.shift()();
    requests[4].resolve(json(200, { items: [] }));
    await flush();
    assert.equal(parts.live.textContent, 'empty');
});
