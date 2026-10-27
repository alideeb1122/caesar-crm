'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const form = require('../../public/js/reservation-ground-form.js');

const messages = { loading: 'loading', empty: 'empty', short: 'short', failed: 'failed', results: ':count found', session: 'session' };

function harness(fetch) {
    const state = { status: [], rendered: [], pages: [] };
    const lookup = form.createLookup({
        url: '/staff/reservations/ground/options?lang=ar', fetch, messages,
        status: (text) => state.status.push(text),
        render: (items) => state.rendered.push(items),
        pages: (body) => state.pages.push(body),
    });
    return { lookup, state };
}

function reply(status, body) {
    return Promise.resolve({ status, json: () => Promise.resolve(body) });
}

test('customer type and payment drive the conditional fields independently', () => {
    assert.deepEqual(form.rules('cash_customer', 'cash_payment'), {
        agent: { shown: false, required: false }, cash: { shown: true, required: true }, customer: { shown: true, required: true },
    });
    assert.deepEqual(form.rules('agent_representative', 'installment'), {
        agent: { shown: true, required: true }, cash: { shown: false, required: false }, customer: { shown: true, required: false },
    });
    assert.deepEqual(form.rules('agent_representative', 'cash_payment').cash, { shown: true, required: true });
    assert.deepEqual(form.rules('', '').customer, { shown: true, required: false });
});

test('amounts are exact thousandths and refuse what the server refuses', () => {
    assert.equal(form.thousandths('0'), 0n);
    assert.equal(form.thousandths('120.5'), 120500n);
    assert.equal(form.thousandths('999999999999999.999'), 999999999999999999n);
    for (const raw of ['-1', '1e3', '01', '1.2345', '1,5', ' 1', '1.', '.5', '1000000000000000']) {
        assert.equal(form.thousandths(raw), null, raw);
    }
});

test('the preview subtracts exactly and flags only a negative result as a loss', () => {
    assert.deepEqual(form.preview('150', '120.5', 'USD'), { amount: 29500n, text: '29.500 USD', loss: false, lossText: '29.500 USD', currency: true });
    const loss = form.preview('0.1', '0.3', 'IQD');
    assert.equal(loss.loss, true);
    assert.equal(loss.text, '-0.200 IQD');
    assert.equal(loss.lossText, '0.200 IQD');
    // Floating point would show 0.30000000000000004 here; the preview never does.
    assert.equal(form.preview('0.3', '0', 'USD').text, '0.300 USD');
    assert.equal(form.preview('100', '100', 'USD').loss, false);
    // The loss is known without a currency, so the confirmation never waits for it.
    assert.deepEqual([form.preview('1', '2', '').loss, form.preview('1', '2', '').currency], [true, false]);
    assert.deepEqual(form.preview('1', '', 'USD'), { issue: 'incomplete' });
    assert.deepEqual(form.preview('1', '-2', 'USD'), { issue: 'money' });
});

test('one character asks for more without a request; a blank search lists the first page', async () => {
    const urls = [];
    const { lookup, state } = harness((url) => { urls.push(url); return reply(200, { items: [], page: 1, last_page: 1 }); });
    assert.equal(await lookup(' م '), 'short');
    assert.equal(urls.length, 0);
    assert.equal(await lookup(''), 'ok');
    assert.equal(urls[0], '/staff/reservations/ground/options?lang=ar&q=&page=1');
    assert.deepEqual(state.status, ['short', 'loading', 'empty']);
});

test('results are rendered with an encoded query and page and announced', async () => {
    const urls = [];
    const { lookup, state } = harness((url) => { urls.push(url); return reply(200, { items: [{ id: 3, name_ar: 'مورد', name_en: null }], page: 2, last_page: 3 }); });
    assert.equal(await lookup('مورد & co', 2), 'ok');
    assert.equal(urls[0], '/staff/reservations/ground/options?lang=ar&q=' + encodeURIComponent('مورد & co') + '&page=2');
    assert.deepEqual(state.rendered, [[{ id: 3, name_ar: 'مورد', name_en: null }]]);
    assert.deepEqual(state.status, ['loading', '1 found']);
    assert.equal(state.pages.at(-1).last_page, 3);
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
    pending[1]({ status: 200, json: () => Promise.resolve({ items: [{ id: 2, name_ar: 'ثاني' }], page: 1, last_page: 1 }) });
    pending[0]({ status: 200, json: () => Promise.resolve({ items: [{ id: 1, name_ar: 'أول' }], page: 1, last_page: 1 }) });
    assert.equal(await second, 'ok');
    assert.equal(await first, 'stale');
    assert.deepEqual(state.rendered, [[{ id: 2, name_ar: 'ثاني' }]]);
});

test('expired session and failures are reported without rendering', async () => {
    let harnessed = harness(() => reply(401, { message: 'x' }));
    assert.equal(await harnessed.lookup('ab'), 'session');
    assert.deepEqual(harnessed.state.rendered, []);
    harnessed = harness(() => reply(503, { message: 'x' }));
    assert.equal(await harnessed.lookup('ab'), 'failed');
    harnessed = harness(() => Promise.reject(new Error('offline')));
    assert.equal(await harnessed.lookup('ab'), 'failed');
    assert.deepEqual(harnessed.state.status, ['loading', 'failed']);
});

test('the module never touches the DOM when loaded as a library', () => {
    assert.equal(form.init({ querySelector: () => null }, {}), null);
    assert.equal(form.format(':count of :total', { count: 2 }), '2 of :total');
});
