const assert = require('node:assert/strict');
const { test } = require('node:test');
const { safeUrl, safeOwnerUrl, validNotices, noticeRow } = require('../../public/js/owner-notification-menu.js');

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
