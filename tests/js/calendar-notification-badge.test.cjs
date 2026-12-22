const { test } = require('node:test');
const assert = require('node:assert/strict');
const { displayNavigation, displayCount, displayFailure, start } = require('../../public/js/calendar-notification-badge.js');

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
    document.querySelectorAll = () => [];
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
    document.querySelectorAll = () => [];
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
        document.querySelectorAll = () => [];
        document.visibilityState = 'visible';
        const environment = { document, fetch: async () => ({ ok: true, json: async () => ({ unread_calendar: 2, unread_total: total }) }),
            setTimeout: () => 10, clearTimeout: () => {}, setInterval: () => 20, clearInterval: () => {} };
        const stop = start(node, environment);
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(node.badge.textContent, expected);
        stop();
    }
});

test('navigation updates both menu copies with contextual text and keeps action counts independent', () => {
    const badges = ['calendar', 'finance', 'visa_returned', 'calendar', 'finance', 'visa_returned'].map(key => ({
        dataset: { navAttention: key, attentionShort: key === 'visa_returned' ? 'Returned :count' : ':count', attentionLabel: key + ': :count' },
        setAttribute(key, value) { this[key] = value; }
    }));
    const document = { querySelectorAll: () => badges };
    displayNavigation(document, { unread_calendar: 3, finance_attention: 2, visa_returned: 120 });
    assert.deepEqual(badges.map(node => node.textContent), ['3', '2', 'Returned 99+', '3', '2', 'Returned 99+']);
    assert.equal(badges[2]['aria-label'], 'visa_returned: 120');
    displayNavigation(document, { unread_calendar: 0, finance_attention: 2, visa_returned: null });
    assert.deepEqual(badges.map(node => node.hidden), [true, false, true, true, false, true]);
    assert.throws(() => displayNavigation(document, { unread_calendar: 1, finance_attention: '2' }));
    displayNavigation(document, {});
    assert.ok(badges.every(node => node.hidden));
});

test('an entry with two kinds of work adds only the counts that apply, and an absent key shows nothing', () => {
    const badge = key => ({ dataset: { navAttention: key, attentionShort: ':count', attentionLabel: key + ': :count' }, setAttribute(name, value) { this[name] = value; } });
    const badges = ['attendance', 'complaints_hr', 'argo_reports', 'argo_updates', 'argo_followups', 'unknown'].map(badge);
    const document = { querySelectorAll: () => badges };
    displayNavigation(document, { unread_attendance: 2, leave_decisions: 3, complaints_hr: 1, argo_reports: 0, argo_followups: 4 });
    assert.deepEqual(badges.map(node => node.textContent), ['5', '1', '', '', '4', '']);
    assert.deepEqual(badges.map(node => node.hidden), [false, false, true, true, false, true]);
    displayNavigation(document, { leave_decisions: 1 });
    assert.deepEqual(badges.map(node => node.textContent), ['1', '', '', '', '', '']);
    assert.throws(() => displayNavigation(document, { unread_attendance: 1, leave_decisions: -1 }));
    assert.equal(badges[0].textContent, '1', 'a broken response changes nothing');
});

test('a count response started before read-all cannot restore stale unread badges', async () => {
    const node = link();
    const document = new EventTarget();
    document.visibilityState = 'visible';
    document.querySelectorAll = () => [];
    const responses = [];
    const environment = { document, fetch: () => new Promise(resolve => responses.push(resolve)),
        setTimeout: () => 10, clearTimeout() {}, setInterval: () => 20, clearInterval() {} };
    const stop = start(node, environment);
    document.dispatchEvent(new Event('notification-updates-read'));
    responses[0]({ ok: true, json: async () => ({ unread_calendar: 5, unread_total: 5 }) });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(node.badge.hidden, true);
    assert.equal(responses.length, 2);
    responses[1]({ ok: true, json: async () => ({ unread_calendar: 0, unread_total: 0 }) });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(node.badge.hidden, true);
    assert.equal(node.badge.textContent, '0');
    stop();
});
test('the announcements menu badge follows its own count and the summary event is shared only after a good response', async () => {
    const badge = { dataset: { navAttention: 'announcements', attentionShort: ':count', attentionLabel: 'New announcements: :count' }, setAttribute(key, value) { this[key] = value; } };
    for (const [payload, ok, shown, events] of [
        [{ unread_calendar: 0, unread_total: 3, unread_announcements: 2, latest_announcement: 41 }, true, '2', 1],
        [{ unread_calendar: 0, unread_total: 1, unread_announcements: 0, latest_announcement: null }, true, '', 1],
        [{}, false, '', 0],
    ]) {
        const node = link();
        const document = new EventTarget();
        document.querySelectorAll = () => [badge];
        document.visibilityState = 'visible';
        const seen = [];
        document.addEventListener('notification-summary', event => seen.push(event.detail));
        const environment = { document, CustomEvent, fetch: async () => ({ ok, json: async () => payload }),
            setTimeout: () => 10, clearTimeout: () => {}, setInterval: () => 20, clearInterval: () => {} };
        const stop = start(node, environment);
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(badge.textContent, shown);
        assert.equal(badge.hidden, shown === '');
        assert.equal(seen.length, events);
        if (events) assert.equal(seen[0].latest_announcement, payload.latest_announcement);
        stop();
    }
});
