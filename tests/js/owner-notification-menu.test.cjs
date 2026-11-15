const assert = require('node:assert/strict');
const { test } = require('node:test');
const { safeUrl, safeOwnerUrl, validNotices, noticeRow, mount } = require('../../public/js/owner-notification-menu.js');

function element(extra = {}) {
    const listeners = {};
    const attributes = {};
    return Object.assign({ hidden: false, disabled: false, textContent: '', dataset: {}, attributes, listeners,
        setAttribute(key, value) { attributes[key] = String(value); }, removeAttribute(key) { delete attributes[key]; },
        getAttribute(key) { return attributes[key] ?? null; }, addEventListener(type, handler) { listeners[type] = handler; },
        querySelectorAll() { return []; }, replaceChildren() {}, focus() {} }, extra);
}

function header(scope, responses) {
    const badge = element({ textContent: '3' });
    const parts = {
        '[data-owner-menu-toggle]': element({ href: '/' + scope + '/notifications', dataset: { calendarUnreadLabel: 'Unread :count' },
            querySelector: () => badge }),
        '[data-owner-menu-panel]': element({ hidden: true, id: scope + '-notifications-panel' }),
        '[data-owner-menu-status]': element(), '[data-owner-menu-items]': element(), '[data-owner-menu-retry]': element({ hidden: true }),
        '[data-owner-read-all]': element({ disabled: true }), '[data-owner-quick-read-all]': element(), '[data-owner-quick-status]': element(),
    };
    const container = { dataset: { menuScope: scope === 'staff' ? 'staff' : undefined, menuUrl: '/' + scope + '/notifications/menu',
        readAllUrl: '/' + scope + '/notifications/read-all', menuReadDone: 'Done', menuQuickFailed: 'Unconfirmed', menuReadFailed: 'Panel failed',
        menuMarking: 'Marking', menuLoading: 'Loading', menuEmpty: 'Empty', menuUnavailable: 'Unavailable' },
    querySelector: selector => parts[selector], contains: () => true };
    const calls = [];
    const events = [];
    const environment = { location: { origin: 'https://crm.example.test' }, setTimeout: () => 1, clearTimeout() {}, addEventListener() {},
        CustomEvent: class { constructor(type) { this.type = type; } },
        document: { addEventListener() {}, dispatchEvent: event => events.push(event.type),
            querySelector: selector => (selector === 'meta[name="csrf-token"]' ? { content: 'csrf-1' } : null) },
        fetch: (url, options) => { calls.push({ url, options }); return responses.shift()(); } };
    mount(container, environment);
    return { parts, badge, calls, events };
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test('header quick action posts once with CSRF without opening the menu, then clears the badge', async () => {
    let release;
    const { parts, badge, calls, events } = header('staff', [() => new Promise(resolve => { release = resolve; })]);
    const quick = parts['[data-owner-quick-read-all]'];
    quick.listeners.click();
    quick.listeners.click();
    assert.equal(calls.length, 1, 'A double click sends one request.');
    assert.equal(quick.getAttribute('aria-disabled'), 'true');
    assert.equal(parts['[data-owner-quick-status]'].textContent, 'Marking');
    assert.equal(calls[0].url, '/staff/notifications/read-all');
    assert.equal(calls[0].options.method, 'POST');
    assert.equal(calls[0].options.redirect, 'error');
    assert.equal(calls[0].options.headers['X-CSRF-TOKEN'], 'csrf-1');
    release({ ok: true, json: async () => ({ marked: 2 }) });
    await settle();
    assert.equal(parts['[data-owner-quick-status]'].textContent, 'Done');
    assert.equal(parts['[data-owner-menu-panel]'].hidden, true, 'The menu stays closed and is not loaded.');
    assert.deepEqual([badge.hidden, badge.textContent], [true, '0']);
    assert.deepEqual(events, ['notification-updates-read'], 'Staff navigation attention is re-fetched from the server.');
    assert.equal(quick.getAttribute('aria-disabled'), null);
});

test('failed, redirected or malformed quick responses are reported as unconfirmed and keep the badge', async () => {
    for (const response of [() => Promise.resolve({ ok: false }), () => Promise.reject(new TypeError('redirect')),
        () => Promise.resolve({ ok: true, json: async () => ({ marked: '2' }) })]) {
        const { parts, badge, events } = header('owner', [response]);
        parts['[data-owner-quick-read-all]'].listeners.click();
        await settle();
        assert.equal(parts['[data-owner-quick-status]'].textContent, 'Unconfirmed');
        assert.deepEqual([badge.hidden, badge.textContent], [false, '3']);
        assert.deepEqual(events, []);
        assert.equal(parts['[data-owner-menu-retry]'].hidden, true, 'The panel retry is not used for the header action.');
    }
});

test('opening the bell only reads the menu list; it never posts a read mark', async () => {
    const { parts, calls } = header('owner', [() => Promise.resolve({ ok: true, json: async () => ({ items: [] }) })]);
    parts['[data-owner-menu-toggle]'].listeners.click({ preventDefault() {} });
    await settle();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/owner/notifications/menu');
    assert.equal(calls[0].options.method, undefined);
});

test('notice destinations cannot leave this origin or the owner workspace', () => {
    const origin = 'https://crm.example.test';
    for (const raw of ['javascript:alert(1)', '//evil.example/owner/calendar/1', 'https://other.test/owner/calendar/1', '/staff/calendar/1', null]) {
        assert.equal(safeOwnerUrl(raw, origin), null);
    }
    assert.equal(safeOwnerUrl('/owner/calendar/1?lang=ar', origin), origin + '/owner/calendar/1?lang=ar');
});

test('staff menu cannot follow owner, external or script destinations', () => {
    const origin = 'https://crm.example.test';
    for (const raw of ['/owner/calendar/1', '//evil.example/staff/notifications', 'https://other.test/staff/calendar', 'javascript:alert(1)', '/staff-fake/path']) {
        assert.equal(safeUrl(raw, origin, 'staff'), null);
    }
    assert.equal(safeUrl('/staff/notifications#notification-1', origin, 'staff'), origin + '/staff/notifications#notification-1');
    assert.equal(safeUrl('/staff/notifications', origin, 'invalid'), null);
});

test('malformed or unbounded responses are refused, not silently shown as an empty inbox', () => {
    const notice = { title: 'Title', text: 'Text', time: '2026-11-06', unread: true, url: null, inbox_url: '/owner/notifications#notification-1' };
    assert.equal(validNotices([notice]), true);
    assert.equal(validNotices([]), true);
    for (const malformed of [null, {}, Array(6).fill(notice), [{ ...notice, unread: 'true' }], [{ ...notice, text: null }], [{ ...notice, state: 'unknown' }]]) {
        assert.equal(validNotices(malformed), false);
    }
});

test('action notices retain explicit text and use a whitelisted icon without treating attention as unread', () => {
    const document = { createElement(tag) {
        return { tag, children: [], dataset: {}, setAttribute() {}, append(...children) { this.children.push(...children); } };
    } };
    for (const [type, icon] of [['finance_failure', 'alert-circle'], ['constructor', 'bell']]) {
        const row = noticeRow({ title: 'Delivery', text: 'Safe summary', time: 'now', unread: false, state: 'attention', type,
            url: '/owner/finance/1', inbox_url: '/staff/notifications#notification-1' },
        { document, origin: 'https://crm.example.test', scope: 'staff', inbox: '/staff/notifications', states: { attention: 'Needs attention' } });
        assert.equal(row.href, 'https://crm.example.test/staff/notifications#notification-1');
        assert.equal(row.children[0].children[0].className, 'ti tabler-' + icon);
        assert.equal(row.children[1].children[3].textContent, 'Needs attention');
        assert.equal(row.children.length, 2);
    }
});

test('calendar content is inserted as text; a missing event link falls back to the personal inbox', () => {
    const document = { createElement(tag) {
        return { tag, children: [], attributes: {}, setAttribute(key, content) { this.attributes[key] = content; }, append(...children) { this.children.push(...children); } };
    } };
    const text = '<img src=x onerror=alert(1)>';
    const row = noticeRow({ title: text, text, time: '2026-11-06', unread: true, url: null, inbox_url: '/owner/notifications#notification-1' },
        { document, origin: 'https://crm.example.test', inbox: '/owner/notifications', unread: 'Unread' });
    assert.equal(row.href, 'https://crm.example.test/owner/notifications#notification-1');
    assert.equal(row.children[1].children[0].textContent, text);
    assert.equal(row.children[1].children[1].textContent, text);
    assert.equal(row.children[2].attributes['aria-label'], 'Unread');
    assert.equal(row.innerHTML, undefined);
});
