const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

function load() {
    const window = {};
    runInNewContext(readFileSync(join(__dirname, '../../public/js/calendar.js'), 'utf8'), { window });
    return window.CaesarCalendar;
}

function page(data, lastPage, status = 200) {
    return { status, ok: status >= 200 && status < 300, json: async () => ({ data, current_page: 1, last_page: lastPage, total: data.length }) };
}

test('runs without a document and exposes only pure helpers to tests', () => {
    const api = load();
    assert.equal(typeof api.loadRange, 'function');
    assert.equal(api.mountCalendar({ getElementById: () => null, querySelector: () => null }, {}), null);
});

test('inclusive all-day end becomes the exclusive FullCalendar end across months and years', () => {
    const { addDays, toCalendarEvent } = load();
    assert.equal(addDays('2026-10-31', 1), '2026-11-01');
    assert.equal(addDays('2026-12-31', 1), '2027-01-01');
    assert.equal(addDays('2028-02-28', 1), '2028-02-29');
    const day = toCalendarEvent({ id: 7, title: 'عطلة', label: 'occasion', all_day: true, start_date: '2026-11-01', end_date: '2026-11-03', starts_at: null, ends_at: null, url: '/staff/calendar/7' }, { occasion: 'success' });
    assert.deepEqual(JSON.parse(JSON.stringify(day)), {
        id: '7', title: 'عطلة', url: '/staff/calendar/7', allDay: true, start: '2026-11-01', end: '2026-11-04',
        classNames: ['bg-label-success'], extendedProps: { label: 'occasion' },
    });
});

test('timed events keep the Damascus wall time from the server without browser conversion', () => {
    const { toCalendarEvent } = load();
    const timed = toCalendarEvent({ id: 3, title: 'x', label: 'unknown', all_day: false, start_date: null, end_date: null, starts_at: '2026-11-01T23:30:00', ends_at: '2026-11-02T00:30:00', url: '/u' }, {});
    assert.equal(timed.start, '2026-11-01T23:30:00');
    assert.equal(timed.end, '2026-11-02T00:30:00');
    assert.equal(timed.allDay, false);
    assert.deepEqual([...timed.classNames], ['bg-label-secondary']);
});

test('today follows Damascus, not the process time zone', () => {
    const { damascusNow } = load();
    // 2026-10-31T22:30Z is already 1 November 01:30 in Damascus (UTC+3).
    assert.equal(damascusNow(new Date(Date.UTC(2026, 9, 31, 22, 30, 0))), '2026-11-01T01:30:00');
});

test('loads every feed page with the label and never silently truncates', async () => {
    const { loadRange } = load();
    const urls = [];
    const fetcher = async (url, options) => {
        urls.push(url);
        assert.equal(options.headers.Accept, 'application/json');
        assert.equal(options.credentials, 'same-origin');
        const number = Number(new URL(url, 'https://crm.test').searchParams.get('page'));
        return page([{ id: number }], 3);
    };
    const items = await loadRange(fetcher, '/staff/calendar/feed?lang=ar', { from: '2026-10-25', until: '2026-12-06', label: 'business' });
    assert.deepEqual([...items].map(item => item.id), [1, 2, 3]);
    assert.deepEqual(urls, [1, 2, 3].map(n => `/staff/calendar/feed?lang=ar&from=2026-10-25&until=2026-12-06&label=business&page=${n}`));
    await assert.rejects(loadRange(async () => page([{ id: 1 }], 5), '/feed', { from: 'a', until: 'b' }, 2), error => error.kind === 'too_many');
});

test('session end, server failure, malformed body and network loss are explicit errors, never an empty list', async () => {
    const { loadRange } = load();
    const range = { from: '2026-11-01', until: '2026-12-01', label: '' };
    await assert.rejects(loadRange(async () => page([], 1, 401), '/feed', range), error => error.kind === 'session');
    await assert.rejects(loadRange(async () => page([], 1, 503), '/feed', range), error => error.kind === 'failed');
    await assert.rejects(loadRange(async () => ({ status: 200, ok: true, json: async () => ({ data: 'x' }) }), '/feed', range), error => error.kind === 'failed');
    await assert.rejects(loadRange(async () => { throw new TypeError('offline'); }, '/feed', range), error => error.kind === 'failed');
    await assert.rejects(loadRange(async () => ({ status: 200, ok: true, json: async () => { throw new SyntaxError('html'); } }), '/feed', range), error => error.kind === 'failed');
});

test('the calendar is read only: no drag, resize or selection writes are enabled', () => {
    const api = load();
    let options;
    const element = { dataset: { texts: JSON.stringify({ views: {}, more: 'more' }), colors: '{}', feedUrl: '/feed?lang=en', initialDate: '2026-11-01', locale: 'en', direction: 'ltr', label: '' }, classList: { add() {}, remove() {} }, setAttribute() {} };
    const stub = () => ({ hidden: false, textContent: '', addEventListener() {} });
    const nodes = {};
    const doc = { getElementById: id => (id === 'calendar' ? element : null), querySelector: selector => (nodes[selector] ??= stub()) };
    const win = { Calendar: function (el, given) { options = given; this.render = () => {}; this.refetchEvents = () => {}; }, fetch: async () => page([], 1) };
    api.mountCalendar(doc, win);
    assert.equal(options.editable, false);
    assert.equal(options.selectable, false);
    assert.equal(options.timeZone, 'UTC');
    assert.equal(options.dateClick, undefined, 'readonly readers get no create shortcut');
    assert.equal(nodes['[data-calendar-shell]'].hidden, false);
    assert.equal(nodes['[data-calendar-fallback]'].hidden, true);
});

test('a late failure from the old period cannot hide the successfully loaded current period', async () => {
    const api = load();
    let options;
    const element = { dataset: { texts: JSON.stringify({ views: {}, more: 'more' }), colors: '{}', feedUrl: '/feed?lang=en' }, classList: { add() {}, remove() {} }, setAttribute() {} };
    const nodes = {};
    const doc = { getElementById: id => id === 'calendar' ? element : null, querySelector: key => (nodes[key] ??= { hidden: false, addEventListener() {} }) };
    const requests = [];
    const win = { Calendar: function (el, config) { options = config; this.render = () => {}; }, fetch: () => new Promise(resolve => requests.push(resolve)) };
    api.mountCalendar(doc, win);
    const period = { startStr: '2026-11-01', endStr: '2026-12-01' };
    let currentLoaded = false;
    options.events(period, () => {}, () => {});
    options.events(period, () => { currentLoaded = true; }, () => {});
    requests[1](page([], 1));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(currentLoaded, true);
    requests[0](page([], 1, 503));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(nodes['[data-calendar-error]'].hidden, true);
    assert.equal(nodes['[data-calendar-fallback]'].hidden, true);
});

test('guest addresses are submitted only for an explicitly enabled meeting', () => {
    const email = {}, checkbox = { checked: false }, label = { value: 'meeting' };
    const field = { querySelectorAll: () => [email] };
    const guests = { querySelectorAll: () => [email, checkbox], querySelector: key => key === 'textarea' ? email : field };
    const nodes = { '[data-external-guests]': guests, '#calendar-label': label, '#calendar-external': checkbox };
    let change;
    const form = { querySelector: key => nodes[key], querySelectorAll: () => [], addEventListener(type, cb) { if (type === 'change') change = cb; } };
    load().enhanceForm({ querySelector: () => form });
    assert.equal(email.disabled, true);
    checkbox.checked = true;
    change({ target: { matches: () => true } });
    assert.equal(email.required, true);
    assert.equal(email.disabled, false);
    label.value = 'business';
    change({ target: { matches: () => true } });
    assert.equal(email.disabled, true);
    assert.equal(checkbox.disabled, true);
});
