const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

test('reference password reveal resets on native submit and browser back without cancelling submission', () => {
    const window = new EventTarget();
    const form = new EventTarget();
    const input = { type: 'password', form };
    const toggle = new EventTarget();
    const attributes = new Map();
    toggle.dataset = { passwordToggle: 'password', showLabel: 'Show password', hideLabel: 'Hide password' };
    toggle.hidden = true;
    toggle.setAttribute = (key, value) => attributes.set(key, value);
    runInNewContext(readFileSync(join(__dirname, '../../public/js/reference-navigation.js'), 'utf8'), {
        window,
        document: { querySelector: () => null, getElementById: () => input, querySelectorAll: () => [toggle] },
    });
    assert.equal(toggle.hidden, false);
    toggle.dispatchEvent(new Event('click'));
    assert.equal(input.type, 'text');
    assert.equal(attributes.get('aria-pressed'), 'true');
    const submit = new Event('submit', { cancelable: true });
    form.dispatchEvent(submit);
    assert.equal(submit.defaultPrevented, false);
    assert.equal(input.type, 'password');
    assert.equal(attributes.get('aria-label'), 'Show password');
    toggle.dispatchEvent(new Event('click'));
    window.dispatchEvent(new Event('pageshow'));
    assert.equal(input.type, 'password');
    assert.equal(attributes.get('aria-pressed'), 'false');
});

function feedbackFixture() {
    const window = new EventTarget();
    const timers = new Map();
    let sequence = 0;
    window.setTimeout = callback => { timers.set(++sequence, callback); return sequence; };
    window.clearTimeout = id => timers.delete(id);
    const form = new EventTarget();
    const attributes = new Map();
    form.valid = true;
    form.checkValidity = () => form.valid;
    form.setAttribute = (name, value) => attributes.set(name, value);
    form.removeAttribute = name => attributes.delete(name);
    const elements = {
        '[data-submit-button]': { disabled: false, dataset: { busyLabel: 'Creating department…' } },
        '[data-submit-label]': { textContent: 'Save department' },
        '[data-submit-spinner]': { hidden: true },
        '[data-submit-icon]': { hidden: false, setAttribute() { this.hidden = true; }, removeAttribute() { this.hidden = false; } },
        '[data-submit-status]': { textContent: '' },
    };
    form.querySelector = selector => elements[selector];
    runInNewContext(readFileSync(join(__dirname, '../../public/js/form-feedback.js'), 'utf8'), {
        document: { querySelectorAll: () => [form] }, window,
    });
    const submit = () => { const event = new Event('submit', { cancelable: true }); form.dispatchEvent(event); return event; };
    const flush = () => { const callbacks = Array.from(timers.values()); timers.clear(); callbacks.forEach(callback => callback()); };
    const idle = () => {
        assert.equal(attributes.has('aria-busy'), false);
        assert.equal(elements['[data-submit-button]'].disabled, false);
        assert.equal(elements['[data-submit-label]'].textContent, 'Save department');
        assert.equal(elements['[data-submit-spinner]'].hidden, true);
        assert.equal(elements['[data-submit-icon]'].hidden, false);
        assert.equal(elements['[data-submit-status]'].textContent, '');
    };
    return { window, form, elements, attributes, submit, flush, idle };
}

test('valid native submit announces the operation and blocks a second submit without cancelling the first', () => {
    const fixture = feedbackFixture();
    assert.equal(fixture.submit().defaultPrevented, false);
    assert.equal(fixture.attributes.get('aria-busy'), 'true');
    assert.equal(fixture.elements['[data-submit-label]'].textContent, 'Creating department…');
    assert.equal(fixture.elements['[data-submit-status]'].textContent, 'Creating department…');
    assert.equal(fixture.elements['[data-submit-spinner]'].hidden, false);
    assert.equal(fixture.elements['[data-submit-icon]'].hidden, true);
    assert.equal(fixture.elements['[data-submit-button]'].disabled, false);
    assert.equal(fixture.submit().defaultPrevented, true);
    fixture.flush();
    assert.equal(fixture.elements['[data-submit-button]'].disabled, true);
});

test('invalid native form remains editable and retry can submit', () => {
    const fixture = feedbackFixture();
    fixture.form.valid = false;
    fixture.submit();
    fixture.flush();
    fixture.idle();
    fixture.form.valid = true;
    fixture.submit();
    assert.equal(fixture.attributes.get('aria-busy'), 'true');
});

test('later submit cancellation and browser back/pageshow both restore usable controls', () => {
    const fixture = feedbackFixture();
    const cancel = event => event.preventDefault();
    fixture.form.addEventListener('submit', cancel);
    fixture.submit();
    fixture.flush();
    fixture.idle();
    fixture.form.removeEventListener('submit', cancel);
    fixture.submit();
    fixture.window.dispatchEvent(new Event('pageshow'));
    fixture.flush();
    fixture.idle();
    fixture.submit();
    fixture.flush();
    fixture.window.dispatchEvent(new Event('pageshow'));
    fixture.idle();
});

test('invalid event resets an already pending form', () => {
    const fixture = feedbackFixture();
    fixture.submit();
    fixture.form.dispatchEvent(new Event('invalid'));
    fixture.flush();
    fixture.idle();
});

test('session polling and explicit activity are AJAX requests; only activity carries CSRF', async () => {
    const warning = { hidden: true, dataset: { statusUrl: '/owner/session-status', activityUrl: '/owner/activity', loginUrl: '/login' } };
    const button = new EventTarget();
    const feedback = { textContent: '' };
    const document = new EventTarget();
    document.getElementById = id => ({ 'idle-warning': warning, 'stay-active': button, 'session-feedback': feedback })[id];
    document.querySelector = () => ({ content: 'test-only-csrf' });
    const calls = [];
    runInNewContext(readFileSync(join(__dirname, '../../public/js/owner-session.js'), 'utf8'), {
        document, window: { setInterval() {}, location: { assign() { throw new Error('Unexpected redirect'); } } },
        fetch: async (url, options) => {
            calls.push({ url, options });
            return { ok: true, status: 200, json: async () => ({ idle_seconds: 1000, absolute_seconds: 5000, warning: false }) };
        },
    });
    await new Promise(resolve => setImmediate(resolve));
    button.dispatchEvent(new Event('click'));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(calls.length, 2);
    assert.equal(calls[0].url, '/owner/session-status');
    assert.equal(calls[0].options.method, 'GET');
    assert.equal(calls[1].url, '/owner/activity');
    assert.equal(calls[1].options.method, 'POST');
    for (const call of calls) assert.equal(call.options.headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(calls[0].options.headers['X-CSRF-TOKEN'], undefined);
    assert.equal(calls[1].options.headers['X-CSRF-TOKEN'], 'test-only-csrf');
});

test('a marked form with ordinary buttons spins the pressed one, stops a second submit and recovers on browser back', () => {
    const window = new EventTarget();
    const timers = [];
    window.setTimeout = callback => timers.push(callback);
    const attributes = new Map();
    const button = () => ({ disabled: false, children: [], prepend(child) { child.owner = this; this.children.unshift(child); } });
    const save = button();
    const send = button();
    const form = new EventTarget();
    form.querySelector = () => null;
    form.querySelectorAll = () => [save, send];
    form.setAttribute = (name, value) => attributes.set(name, value);
    form.removeAttribute = name => attributes.delete(name);
    runInNewContext(readFileSync(join(__dirname, '../../public/js/form-feedback.js'), 'utf8'), {
        window,
        document: {
            querySelectorAll: () => [form],
            createElement: () => ({ setAttribute() {}, remove() { if (this.owner) this.owner.children = []; } }),
        },
    });
    const submit = submitter => { const event = new Event('submit', { cancelable: true }); event.submitter = submitter; form.dispatchEvent(event); return event; };
    assert.equal(submit(send).defaultPrevented, false);
    assert.equal(send.children.length, 1);
    assert.equal(save.children.length, 0);
    assert.equal(send.disabled, false, 'The pressed name and value are read before anything is disabled.');
    timers.splice(0).forEach(callback => callback());
    assert.deepEqual([save.disabled, send.disabled, attributes.get('aria-busy')], [true, true, 'true']);
    assert.equal(submit(send).defaultPrevented, true);
    window.dispatchEvent(new Event('pageshow'));
    assert.deepEqual([save.disabled, send.disabled, send.children.length, attributes.has('aria-busy')], [false, false, 0, false]);
    assert.equal(submit(save).defaultPrevented, false);
});
