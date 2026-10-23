const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const source = readFileSync(join(__dirname, '../../public/js/finance-retry.js'), 'utf8');
const MESSAGES = { accepted: 'Accepted.', replayed: 'Replayed.', uncertain: 'Unknown outcome.', reason_invalid: 'Reason needed.',
    state_changed: 'State changed.', refused: 'Refused.', signed_out: 'Signed out.', forbidden: 'Forbidden.' };

// DOM, fetch, timers, crypto and storage are the boundaries; the script itself runs unmodified.
function fixture({ owner = false, crypto = true, abort = true, responses = [] } = {}) {
    const requests = [];
    const timers = [];
    const log = [];
    function element(attributes = {}) {
        const node = new EventTarget();
        const attrs = new Map(Object.entries(attributes));
        const classes = new Set();
        Object.assign(node, { hidden: attrs.has('hidden'), disabled: attrs.has('disabled'), readOnly: false, textContent: '', className: '', value: '',
            classList: { add: (name) => classes.add(name), remove: (name) => classes.delete(name), contains: (name) => classes.has(name) },
            getAttribute: (key) => attrs.get(key) ?? null, setAttribute: (key, value) => attrs.set(key, String(value)),
            removeAttribute: (key) => attrs.delete(key), hasAttribute: (key) => attrs.has(key),
            focus: () => log.push(['focus', node.name]), click: () => node.dispatchEvent(new Event('click')),
        });
        // Server text must never become markup.
        Object.defineProperty(node, 'innerHTML', { set: () => { throw new Error('innerHTML must not be used'); }, get: () => '' });
        return node;
    }
    const nodes = {
        '[data-retry-start]': element({ disabled: '' }), '[data-retry-confirm]': element({ hidden: '' }), '[data-retry-confirm-button]': element(),
        '[data-retry-cancel]': element(), '[data-retry-progress]': element({ hidden: '' }), '[data-retry-result]': element({ hidden: '' }),
        '[data-retry-message]': element(), '[data-retry-again]': element({ hidden: '' }), '[data-retry-reload-warning]': element({ hidden: '' }),
        'input[name="_token"]': Object.assign(element(), { value: 'csrf-token-value' }),
    };
    if (owner) {
        nodes['textarea[name="reason"]'] = element();
        nodes['[data-retry-reason-error]'] = element();
    }
    for (const [selector, node] of Object.entries(nodes)) {
        node.name = selector;
    }
    const form = element({ 'data-endpoint': '/owner/finance-delivery/7/retry?lang=en', 'data-messages': JSON.stringify(MESSAGES) });
    form.querySelector = (selector) => nodes[selector] ?? null;
    const queue = [...responses];
    const forbidden = (name) => new Proxy({}, { get: () => { throw new Error(`${name} must not be used`); } });
    let uuid = 0;
    const window = {
        crypto: crypto ? { randomUUID: () => `0000000-key-${String(++uuid).padStart(8, '0')}` } : undefined,
        AbortController: abort ? AbortController : undefined,
        setTimeout: (callback, delay) => timers.push({ callback, delay }) - 1,
        clearTimeout: (id) => { if (timers[id]) timers[id].cleared = true; },
        location: { reload: () => log.push(['reload']) },
        localStorage: forbidden('localStorage'), sessionStorage: forbidden('sessionStorage'),
        fetch: (url, options) => {
            requests.push({ url, method: options.method, headers: options.headers, body: Object.fromEntries(options.body), signal: options.signal });
            const next = queue.shift();
            if (next === 'hang') {
                return new Promise(() => {});
            }
            if (next === 'network') {
                return Promise.reject(new TypeError('Failed to fetch'));
            }
            // Headers arrived; 'stall' is a body that never finishes.
            const json = () => (next.stall ? new Promise(() => {}) : next.raw ? Promise.reject(new SyntaxError('bad')) : Promise.resolve(next.body));
            return Promise.resolve({ status: next.status, json });
        },
    };
    const document = { querySelectorAll: (selector) => (selector === 'form[data-finance-retry]' ? [form] : []) };
    runInNewContext(source, { window, document, URLSearchParams, Promise, Uint8Array, Array, JSON, Number, Object, Error, Event });
    const settle = () => new Promise((resolve) => setImmediate(resolve));
    const fire = (name) => nodes[name].click();
    const timeout = () => timers.filter((timer) => timer.delay === 20000 && !timer.cleared).forEach((timer) => { timer.cleared = true; timer.callback(); });

    return { form, nodes, requests, timers, log, settle, fire, timeout,
        start: nodes['[data-retry-start]'], confirm: nodes['[data-retry-confirm]'], result: nodes['[data-retry-result]'],
        message: nodes['[data-retry-message]'], again: nodes['[data-retry-again]'], reason: nodes['textarea[name="reason"]'], reasonError: nodes['[data-retry-reason-error]'] };
}

const ok = (replayed = false, message = 'x') => ({ status: 200, body: { id: 7, replayed, message } });

test('without a secure random source the button stays disabled and nothing is sent', async () => {
    const page = fixture({ crypto: false });
    assert.equal(page.start.disabled, true);
    page.fire('[data-retry-start]');
    page.fire('[data-retry-confirm-button]');
    await page.settle();
    assert.deepEqual(page.requests, []);
});

test('head: inline confirmation, one guarded POST with CSRF and a secure key, honest accepted text then one reload', async () => {
    const page = fixture({ responses: [ok(false, '<img src=x onerror=alert(1)>')] });
    assert.equal(page.start.disabled, false);
    page.fire('[data-retry-start]');
    assert.equal(page.confirm.hidden, false);
    page.fire('[data-retry-cancel]');
    assert.equal(page.confirm.hidden, true);
    assert.equal(page.start.disabled, false);
    assert.deepEqual(page.requests, []);

    page.fire('[data-retry-start]');
    page.fire('[data-retry-confirm-button]');
    page.fire('[data-retry-confirm-button]');
    page.fire('[data-retry-again]');
    assert.equal(page.requests.length, 1, 'double clicks send once');
    assert.equal(page.form.getAttribute('aria-busy'), 'true');
    await page.settle();
    const [request] = page.requests;
    assert.equal(request.method, 'POST');
    assert.equal(request.url, '/owner/finance-delivery/7/retry?lang=en');
    assert.equal(request.headers.Accept, 'application/json');
    assert.deepEqual(Object.keys(request.body).sort(), ['_token', 'idempotency_key']);
    assert.equal(request.body._token, 'csrf-token-value');
    assert.match(request.body.idempotency_key, /^[A-Za-z0-9-]{16,64}$/);
    assert.equal(page.message.textContent, MESSAGES.accepted, 'local text, never the server body');
    assert.equal(page.result.hidden, false);
    assert.equal(page.start.hidden, true);
    assert.equal(page.form.hasAttribute('aria-busy'), false);
    assert.deepEqual(page.log.filter(([kind]) => kind === 'reload'), []);
    page.timers.find((timer) => timer.delay === 2500).callback();
    assert.deepEqual(page.log.filter(([kind]) => kind === 'reload'), [['reload']]);
    assert.equal(page.timers.filter((timer) => timer.delay === 2500).length, 1, 'no polling');
});

test('owner: reason required; uncertain outcomes freeze and resend the exact key and reason until a known result', async () => {
    const page = fixture({ owner: true, responses: [{ status: 503, body: { outcome: 'uncertain', message: 'x' } }, 'network', { status: 200, raw: true }, 'hang', ok(true)] });
    page.reason.value = '   ';
    page.fire('[data-retry-start]');
    assert.equal(page.confirm.hidden, true);
    assert.equal(page.reasonError.textContent, MESSAGES.reason_invalid);
    assert.equal(page.reason.getAttribute('aria-invalid'), 'true');
    page.reason.value = 'x'.repeat(1001);
    page.fire('[data-retry-start]');
    assert.equal(page.confirm.hidden, true);

    page.reason.value = 'Recipient address corrected';
    page.fire('[data-retry-start]');
    assert.equal(page.reason.readOnly, true, 'the confirmed reason is the one sent');
    page.fire('[data-retry-confirm-button]');
    await page.settle();
    assert.equal(page.message.textContent, MESSAGES.uncertain);
    assert.equal(page.again.hidden, false);
    assert.equal(page.reason.readOnly, true);
    assert.equal(page.start.disabled, true);
    // A new command cannot start while the previous outcome is unknown.
    page.fire('[data-retry-start]');
    page.fire('[data-retry-confirm-button]');
    assert.equal(page.requests.length, 1);

    for (let i = 0; i < 2; i++) { // network failure, then a 200 that is not the documented JSON
        page.fire('[data-retry-again]');
        await page.settle();
        assert.equal(page.message.textContent, MESSAGES.uncertain);
    }
    page.fire('[data-retry-again]');
    await page.settle();
    page.timeout();
    await page.settle();
    assert.equal(page.message.textContent, MESSAGES.uncertain, 'a timeout is uncertain, not a failure');
    assert.equal(page.requests[3].signal.aborted, true);
    page.fire('[data-retry-again]');
    await page.settle();
    assert.equal(page.requests.length, 5);
    for (const request of page.requests) {
        assert.deepEqual(request.body, { _token: 'csrf-token-value', idempotency_key: page.requests[0].body.idempotency_key, reason: 'Recipient address corrected' });
    }
    assert.equal(page.message.textContent, MESSAGES.replayed);
    assert.equal(page.again.hidden, true);
});

test('owner: a refused reason keeps the text editable and the next command uses a fresh key', async () => {
    const page = fixture({ owner: true, responses: [{ status: 422, body: { message: 'x', errors: { reason: ['<b>bad</b>'] } } }, ok()] });
    page.reason.value = 'سبب';
    page.fire('[data-retry-start]');
    page.fire('[data-retry-confirm-button]');
    await page.settle();
    assert.equal(page.reason.value, 'سبب');
    assert.equal(page.reason.readOnly, false);
    assert.equal(page.reasonError.textContent, MESSAGES.reason_invalid);
    assert.equal(page.start.disabled, false);
    page.reason.value = 'سبب أوضح';
    page.fire('[data-retry-start]');
    assert.equal(page.reason.classList.contains('is-invalid'), false);
    page.fire('[data-retry-confirm-button]');
    await page.settle();
    assert.notEqual(page.requests[1].body.idempotency_key, page.requests[0].body.idempotency_key);
    assert.equal(page.requests[1].body.reason, 'سبب أوضح');
    assert.equal(page.message.textContent, MESSAGES.accepted);
});

test('known refusals show local text, stay locked and never offer the same-request resend', async () => {
    const cases = [
        [{ status: 422, body: { message: 'x', errors: { notification: ['busy'] } } }, 'state_changed'],
        [{ status: 422, body: { message: 'x', errors: { idempotency_key: ['bad'] } } }, 'refused'],
        [{ status: 401, body: { message: 'x' } }, 'signed_out'],
        [{ status: 419, raw: true }, 'signed_out'],
        [{ status: 403, body: { message: 'x' } }, 'forbidden'],
        [{ status: 404, body: { message: '<script>x</script>' } }, 'forbidden'],
    ];
    for (const [response, key] of cases) {
        const page = fixture({ responses: [response] });
        page.fire('[data-retry-start]');
        page.fire('[data-retry-confirm-button]');
        await page.settle();
        assert.equal(page.message.textContent, MESSAGES[key], key);
        assert.equal(page.again.hidden, true);
        assert.equal(page.start.disabled, true);
        page.fire('[data-retry-again]');
        page.fire('[data-retry-start]');
        assert.equal(page.requests.length, 1);
        assert.deepEqual(page.log.filter(([kind]) => kind === 'reload'), []);
    }
});

test('a body that never finishes times out as uncertain, with or without AbortController, and resends the exact payload', async () => {
    for (const abort of [true, false]) {
        const page = fixture({ owner: true, abort, responses: [{ status: 200, stall: true }, ok()] });
        page.reason.value = 'Reason';
        page.fire('[data-retry-start]');
        page.fire('[data-retry-confirm-button]');
        await page.settle();
        assert.equal(page.result.hidden, true, 'still waiting, not resolved');
        page.fire('[data-retry-confirm-button]');
        page.fire('[data-retry-again]');
        assert.equal(page.requests.length, 1, 'busy guard while waiting');
        page.timeout();
        await page.settle();
        assert.equal(page.message.textContent, MESSAGES.uncertain);
        assert.equal(page.reason.readOnly, true);
        page.fire('[data-retry-again]');
        await page.settle();
        assert.deepEqual(page.requests[1].body, page.requests[0].body);
        assert.equal(page.message.textContent, MESSAGES.accepted);
    }
});

test('a refusal after an uncertain attempt shows only the neutral refusal and offers no new command', async () => {
    const page = fixture({ responses: [{ status: 503, body: { outcome: 'uncertain' } }, { status: 401, body: { message: 'x' } }] });
    page.fire('[data-retry-start]');
    page.fire('[data-retry-confirm-button]');
    await page.settle();
    page.fire('[data-retry-again]');
    await page.settle();
    assert.equal(page.requests[1].body.idempotency_key, page.requests[0].body.idempotency_key);
    assert.equal(page.message.textContent, MESSAGES.signed_out);
    assert.equal(page.again.hidden, true);
    assert.equal(page.start.disabled, true);
    page.fire('[data-retry-start]');
    page.fire('[data-retry-confirm-button]');
    page.fire('[data-retry-again]');
    assert.equal(page.requests.length, 2);
});

test('the form itself never submits natively', () => {
    const page = fixture();
    const event = new Event('submit', { cancelable: true });
    page.form.dispatchEvent(event);
    assert.equal(event.defaultPrevented, true);
    assert.deepEqual(page.requests, []);
});
