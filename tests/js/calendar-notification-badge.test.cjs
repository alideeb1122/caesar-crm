const { test } = require('node:test');
const assert = require('node:assert/strict');
const { displayCount, displayFailure, start } = require('../../public/js/calendar-notification-badge.js');

function link() {
    const badge = { hidden: true, textContent: '' };
    const attributes = {};
    return { badge, attributes, dataset: { calendarUnreadUrl: '/staff/notifications/summary', calendarUnreadLabel: 'Unread :count', calendarUnreadError: 'Unavailable' },
        querySelector: () => badge, setAttribute: (key, value) => { attributes[key] = value; } };
}

test('calendar badge reflects zero, many and unavailable without pretending a failure is zero', () => {
    const node = link();
    displayCount(node, 0);
    assert.equal(node.badge.hidden, true);
    displayCount(node, 120);
    assert.equal(node.badge.textContent, '99+');
    assert.equal(node.attributes['aria-label'], 'Unread 120');
    displayFailure(node);
    assert.equal(node.badge.hidden, false);
    assert.equal(node.badge.textContent, '!');
    assert.equal(node.attributes['aria-label'], 'Unavailable');
    for (const count of [-1, 1.5, '2', null, Number.NaN]) assert.throws(() => displayCount(node, count));
});

test('poller uses the authenticated JSON boundary and stops timers and late writes on page hide', async () => {
    const node = link();
    let complete;
    let request;
    let timerCleared = false;
    const document = new EventTarget();
    document.visibilityState = 'visible';
    const environment = { document,
        fetch: (url, options) => { request = { url, options }; return new Promise(resolve => { complete = resolve; }); },
        setTimeout: () => 10, clearTimeout: () => {}, setInterval: () => 20, clearInterval: id => { timerCleared = id === 20; } };
    const stop = start(node, environment);
    assert.equal(request.url, '/staff/notifications/summary');
    assert.equal(request.options.credentials, 'same-origin');
    assert.equal(request.options.redirect, 'error');
    stop();
    assert.equal(timerCleared, true);
    assert.equal(request.options.signal.aborted, true);
    complete({ ok: true, json: async () => ({ unread_calendar: 7 }) });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(node.badge.hidden, true);
});

test('hidden pages do not poll until visible and real JSON updates the badge', async () => {
    const node = link();
    let calls = 0;
    const document = new EventTarget();
    document.visibilityState = 'hidden';
    const environment = { document, fetch: async () => { calls++; return { ok: true, json: async () => ({ unread_calendar: 3 }) }; },
        setTimeout: () => 10, clearTimeout: () => {}, setInterval: () => 20, clearInterval: () => {} };
    const stop = start(node, environment);
    assert.equal(calls, 0);
    document.visibilityState = 'visible';
    document.dispatchEvent(new Event('visibilitychange'));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls, 1);
    assert.equal(node.badge.textContent, '3');
    stop();
});

test('the staff badge uses the combined total and never hides an invalid total behind a valid calendar count', async () => {
    for (const [total, expected] of [[5, '5'], [null, '!'], ['5', '!'], [-1, '!']]) {
        const node = link();
        const document = new EventTarget();
        document.visibilityState = 'visible';
        const environment = { document, fetch: async () => ({ ok: true, json: async () => ({ unread_calendar: 2, unread_total: total }) }),
            setTimeout: () => 10, clearTimeout: () => {}, setInterval: () => 20, clearInterval: () => {} };
        const stop = start(node, environment);
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(node.badge.textContent, expected);
        stop();
    }
});
