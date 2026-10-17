const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const source = readFileSync(join(__dirname, '../../public/js/password-recovery.js'), 'utf8');
// Laravel's encrypted payloads are standard base64, so real links carry + / = rawurlencoded.
const TOKEN = Buffer.from('synthetic-test-only').toString('base64').replace(/=+$/, '') + '+/==';

// Browser DOM, history, clipboard and storage are the boundaries; the script itself runs unmodified.
function fixture({ url = '/password/reset?lang=en', retained = '', page = 'reset', clipboard } = {}) {
    const log = [];
    const timers = [];
    function element(attributes = {}) {
        const node = new EventTarget();
        const attrs = new Map(Object.entries(attributes));
        Object.assign(node, { hidden: attrs.has('hidden'), textContent: '', dataset: {}, removed: false,
            getAttribute: (key) => attrs.get(key) ?? null,
            setAttribute: (key, value) => attrs.set(key, String(value)),
            remove: () => { node.removed = true; },
        });
        return node;
    }
    const parsed = new URL(url, 'https://crm.example');
    const location = { pathname: parsed.pathname, search: parsed.search, hash: parsed.hash };
    const history = { replaceState(state, title, next) {
        log.push(['replaceState', next]);
        const target = new URL(next, 'https://crm.example');
        Object.assign(location, { pathname: target.pathname, search: target.search, hash: target.hash });
    } };
    const forbidden = (name) => new Proxy({}, { get: () => { log.push([name]); throw new Error(`${name} must not be used`); } });
    const window = Object.assign(new EventTarget(), { location, history,
        setTimeout: (callback) => timers.push(callback),
        navigator: clipboard ? { clipboard } : {},
        print: () => log.push(['print']),
        localStorage: forbidden('localStorage'), sessionStorage: forbidden('sessionStorage'), fetch: () => log.push(['fetch']),
    });

    let tokenValue = retained;
    const token = element();
    Object.defineProperty(token, 'value', { get: () => tokenValue, set: (value) => { log.push(['token', value]); tokenValue = value; } });
    const form = element();
    form.submit = form.requestSubmit = () => log.push(['submit']);
    const submit = Object.assign(element(), { disabled: false });
    form.querySelector = (selector) => ({ 'input[name="token"]': token, '[data-submit-button]': submit })[selector] ?? null;
    const missing = element({ hidden: '' });
    const language = element({ href: '/password/reset?lang=ar', hreflang: 'ar' });

    const codeItems = ['a1b2c3d4e5f60718293a4b5c6d7e8f90', '0f1e2d3c4b5a69788796a5b4c3d2e1f0'].map((code) => Object.assign(element(), { textContent: ` ${code} ` }));
    const list = Object.assign(element(), { querySelectorAll: () => codeItems });
    const copy = element({ hidden: '' }), print = element({ hidden: '' });
    const codes = Object.assign(element(), { querySelector: (selector) => ({ '[data-recovery-code-list]': list, '[data-recovery-copy]': copy, '[data-recovery-print]': print })[selector] ?? null });
    const status = Object.assign(element(), { dataset: { copied: 'Codes copied.', failed: 'Copy failed.' } });
    const cleared = element({ hidden: '' });

    const nodes = page === 'reset'
        ? { 'form[data-recovery-reset]': form, '[data-recovery-missing]': missing, 'body.password-recovery a[hreflang]': language }
        : { '[data-recovery-codes]': codes, '[data-recovery-copy-status]': status, '[data-recovery-codes-cleared]': cleared, 'body.password-recovery a[hreflang]': language };
    const document = {
        body: { classList: { contains: (name) => name === 'password-recovery' } },
        querySelector: (selector) => nodes[selector] ?? null,
        set cookie(value) { log.push(['cookie', value]); },
    };
    const console = new Proxy({}, { get: (target, name) => () => log.push(['console', name]) });
    runInNewContext(source, { document, window, console, URLSearchParams });
    const flush = () => { while (timers.length) timers.shift()(); };
    return { log, location, token, submit, missing, language, form, codes, copy, print, status, cleared, window, flush,
        url: () => location.pathname + location.search + location.hash };
}

const sideEffects = (log) => log.filter(([name]) => !['replaceState', 'token'].includes(name));

test('a fragment token is copied into the hidden field only after the URL is stripped', () => {
    const screen = fixture({ url: `/password/reset?lang=en#token=${encodeURIComponent(TOKEN)}` });
    assert.equal(screen.token.value, TOKEN);
    assert.equal(screen.url(), '/password/reset?lang=en');
    assert.deepEqual(screen.log.map(([name]) => name), ['replaceState', 'token']);
    assert.equal(screen.missing.hidden, true);
    assert.deepEqual(sideEffects(screen.log), []);
});

test('standard-base64 tokens up to exactly 1024 characters are accepted and enable submit', () => {
    for (const value of ['A'.repeat(1024), 'A'.repeat(1022) + '==', 'ab+/cd=']) {
        const screen = fixture({ url: `/password/reset#token=${encodeURIComponent(value)}` });
        assert.equal(screen.token.value, value);
        assert.equal(screen.submit.disabled, false);
        assert.equal(screen.url(), '/password/reset');
    }
});

test('base64url characters the server rejects are never used', () => {
    for (const value of ['abc-DEF', 'abc_DEF', 'A'.repeat(1021) + '-==']) {
        const screen = fixture({ url: `/password/reset#token=${value}` });
        assert.equal(screen.token.value, '', value);
        assert.equal(screen.submit.disabled, true);
        assert.equal(screen.url(), '/password/reset');
    }
});

test('malformed, unencoded-plus and over-length fragments are stripped but never used', () => {
    for (const value of ['', 'abc%20def', '%3Cscript%3E', 'a"b', 'abc+def', 'a=b', 'A'.repeat(1025)]) {
        const screen = fixture({ url: `/password/reset?lang=ar#token=${value}` });
        assert.equal(screen.token.value, '', value);
        assert.equal(screen.url(), '/password/reset?lang=ar');
        assert.equal(screen.missing.hidden, false);
        assert.equal(screen.submit.disabled, true);
    }
});

test('query-string tokens are removed from the address bar and rejected', () => {
    const screen = fixture({ url: `/password/reset?token=${encodeURIComponent(TOKEN)}&lang=ar` });
    assert.equal(screen.token.value, '');
    assert.equal(screen.url(), '/password/reset?lang=ar');
    assert.equal(screen.missing.hidden, false);
});

test('a token retained by a failed POST re-render survives missing or malformed fragments', () => {
    const plain = fixture({ url: '/password/reset?lang=en', retained: TOKEN });
    assert.equal(plain.token.value, TOKEN);
    assert.deepEqual(plain.log, []);
    assert.equal(plain.missing.hidden, true);
    assert.equal(plain.submit.disabled, false);
    plain.submit.disabled = false;
    plain.window.dispatchEvent(new Event('pageshow'));
    assert.equal(plain.submit.disabled, false);
    const empty = fixture();
    empty.submit.disabled = false;
    empty.window.dispatchEvent(new Event('pageshow'));
    assert.equal(empty.submit.disabled, true);
    assert.deepEqual(sideEffects(empty.log), []);
    const malformed = fixture({ url: '/password/reset#token=bad%20value', retained: TOKEN });
    assert.equal(malformed.token.value, TOKEN);
    assert.equal(malformed.url(), '/password/reset');
});

test('a later link opened in the same tab replaces the token through hashchange', () => {
    const screen = fixture({ url: '/password/reset#token=first' });
    screen.location.hash = '#token=second';
    screen.window.dispatchEvent(new Event('hashchange'));
    assert.equal(screen.token.value, 'second');
    assert.equal(screen.url(), '/password/reset');
    assert.deepEqual(sideEffects(screen.log), []);
});

test('the language switch carries the token only in an encoded fragment while navigating', () => {
    const screen = fixture({ url: `/password/reset?lang=en#token=${encodeURIComponent(TOKEN)}` });
    assert.equal(screen.language.getAttribute('href'), '/password/reset?lang=ar');
    screen.language.dispatchEvent(new Event('click'));
    assert.equal(screen.language.getAttribute('href'), `/password/reset?lang=ar#token=${encodeURIComponent(TOKEN)}`);
    assert.equal(new URLSearchParams(screen.language.getAttribute('href').split('#')[1]).get('token'), TOKEN);
    screen.flush();
    assert.equal(screen.language.getAttribute('href'), '/password/reset?lang=ar');
    screen.language.dispatchEvent(new Event('click'));
    screen.window.dispatchEvent(new Event('pagehide'));
    assert.equal(screen.language.getAttribute('href'), '/password/reset?lang=ar');

    const empty = fixture();
    empty.language.dispatchEvent(new Event('click'));
    assert.equal(empty.language.getAttribute('href'), '/password/reset?lang=ar');
});

test('one-time codes copy only on an explicit click and leave the page on pagehide', async () => {
    const writes = [];
    const screen = fixture({ page: 'codes', url: '/owner/recovery-codes?lang=en', clipboard: { writeText: async (text) => { writes.push(text); } } });
    assert.deepEqual(screen.log, [['replaceState', '/owner/recovery-codes?lang=en']]);
    assert.equal(screen.copy.hidden, false);
    assert.equal(screen.print.hidden, false);
    assert.deepEqual(writes, []);
    screen.copy.dispatchEvent(new Event('click'));
    await new Promise(setImmediate);
    assert.deepEqual(writes, ['a1b2c3d4e5f60718293a4b5c6d7e8f90\n0f1e2d3c4b5a69788796a5b4c3d2e1f0']);
    assert.equal(screen.status.textContent, 'Codes copied.');
    screen.print.dispatchEvent(new Event('click'));
    assert.deepEqual(screen.log.at(-1), ['print']);

    screen.window.dispatchEvent(new Event('pagehide'));
    assert.equal(screen.codes.removed, true);
    assert.equal(screen.cleared.hidden, false);
    assert.equal(screen.status.textContent, '');
    assert.deepEqual(sideEffects(screen.log), [['print']]);
});

test('clipboard failure or absence keeps manual selection and explains the fallback', async () => {
    const failing = fixture({ page: 'codes', clipboard: { writeText: () => Promise.reject(new Error('denied')) } });
    failing.copy.dispatchEvent(new Event('click'));
    await new Promise(setImmediate);
    assert.equal(failing.status.textContent, 'Copy failed.');
    assert.equal(failing.codes.removed, false);

    const unsupported = fixture({ page: 'codes' });
    assert.equal(unsupported.copy.hidden, true);
});
