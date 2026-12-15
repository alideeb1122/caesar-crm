const { test } = require('node:test');
const assert = require('node:assert/strict');
const { countFrame, countUp, bellWatcher, dismissible } = require('../../public/js/workspace-interactions.js');

// The DOM is the boundary: a few elements with the properties the script reads and writes.
function element(tag, documentRef) {
    const attributes = new Map();
    const classes = new Set();
    const listeners = {};
    const node = {
        tagName: tag, ownerDocument: documentRef, children: [], hidden: false, style: {}, title: '', type: '', className: '',
        setAttribute: (key, value) => attributes.set(key, String(value)), getAttribute: key => attributes.has(key) ? attributes.get(key) : null,
        hasAttribute: key => attributes.has(key),
        classList: { add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name) },
        append(...items) { node.children.push(...items); },
        replaceChildren(...items) { node.children = items; },
        querySelector: selector => node.children.find(child => typeof child === 'object' && selector === '[data-status-dismiss-button]' && child.hasAttribute('data-status-dismiss-button')) ?? null,
        addEventListener: (name, callback) => { listeners[name] = callback; },
        click: () => listeners.click?.(),
        focus: () => { documentRef.focused = node; },
        offsetWidth: 1,
        get textContent() { return node.children.map(child => typeof child === 'string' ? child : child.textContent).join(''); },
        set textContent(value) { node.children = [String(value)]; },
    };
    return node;
}

function fakeDocument() {
    const documentRef = { focused: null, byId: {} };
    documentRef.createElement = tag => element(tag, documentRef);
    documentRef.getElementById = id => documentRef.byId[id] ?? null;
    return documentRef;
}

function environment({ reduced = false, stored = null, storageFails = false } = {}) {
    const frames = [];
    const timers = [];
    const storage = new Map(stored === null ? [] : [['caesar-bell-unread:/staff/notifications', stored]]);
    return {
        frames, timers, storage,
        matchMedia: () => ({ matches: reduced }),
        requestAnimationFrame: callback => frames.push(callback),
        cancelAnimationFrame() {},
        addEventListener() {},
        setTimeout: callback => timers.push(callback),
        sessionStorage: {
            getItem(key) { if (storageFails) throw new Error('blocked'); return storage.has(key) ? storage.get(key) : null; },
            setItem(key, value) { if (storageFails) throw new Error('blocked'); storage.set(key, value); },
        },
        run(now) { const pending = frames.splice(0); pending.forEach(callback => callback(now)); },
    };
}

test('the counter eases from zero to exactly the printed value', () => {
    assert.equal(countFrame(48, 0), 0);
    assert.equal(countFrame(48, 600), 48);
    assert.equal(countFrame(48, 10_000), 48);
    let previous = 0;
    for (let elapsed = 0; elapsed <= 600; elapsed += 50) {
        const value = countFrame(48, elapsed);
        assert.ok(value >= previous && value <= 48);
        previous = value;
    }
});

test('a printed integer counts up visually while assistive technology hears the final value, then the text is restored', () => {
    const documentRef = fakeDocument();
    const number = element('span', documentRef);
    number.textContent = '12';
    const env = environment();
    assert.equal(countUp(number, env), true);
    const [spoken, visual] = number.children;
    assert.equal(spoken.className, 'sr-only');
    assert.equal(spoken.textContent, '12');
    assert.equal(visual.getAttribute('aria-hidden'), 'true');
    assert.equal(visual.style.minInlineSize, '2ch');
    env.run(0); env.run(300);
    assert.ok(Number(visual.textContent) > 0 && Number(visual.textContent) < 12);
    env.run(700);
    assert.deepEqual(number.children, ['12']);
    assert.equal(countUp(number, env), false, 'Counted once only.');
});

test('reduced motion, tiny values and anything but a plain integer stay exactly as printed', () => {
    for (const [text, options] of [['25', { reduced: true }], ['1', {}], ['0', {}], ['1,200', {}], ['—', {}], ['12 %', {}]]) {
        const number = element('span', fakeDocument());
        number.textContent = text;
        const env = environment(options);
        assert.equal(countUp(number, env), false, text);
        assert.deepEqual(number.children, [text]);
        assert.equal(env.frames.length, 0);
    }
});

test('the bell rings only when the unread total rises above the last total this tab saw', () => {
    const bell = element('a', fakeDocument());
    bell.setAttribute('href', '/staff/notifications');
    const env = environment();
    const onSummary = bellWatcher(bell, env);
    assert.equal(onSummary({ detail: { unread_total: 3 } }), false, 'The first summary is a silent baseline.');
    assert.equal(onSummary({ detail: { unread_total: 3 } }), false);
    assert.equal(onSummary({ detail: { unread_total: 4 } }), true);
    assert.equal(bell.classList.contains('is-ringing'), true);
    env.timers.forEach(callback => callback());
    assert.equal(bell.classList.contains('is-ringing'), false);
    assert.equal(onSummary({ detail: { unread_total: 1 } }), false, 'Reading lowers the total without ringing.');
    assert.equal(onSummary({ detail: { unread_total: -1 } }), false);
    assert.equal(onSummary({ detail: { unread_total: '9' } }), false);
    assert.equal(onSummary({ detail: {} }), false);
    assert.equal(env.storage.get('caesar-bell-unread:/staff/notifications'), '1', 'Invalid summaries never replace the last valid total.');
    assert.equal(onSummary({ detail: { unread_calendar: 2 } }), true, 'The Owner summary reports calendar unread only.');
});

test('a rise since the previous page rings; reduced motion and blocked storage never ring wrongly', () => {
    const bell = element('a', fakeDocument());
    bell.setAttribute('href', '/staff/notifications');
    assert.equal(bellWatcher(bell, environment({ stored: '2' }))({ detail: { unread_total: 5 } }), true);
    assert.equal(bellWatcher(bell, environment({ stored: '5' }))({ detail: { unread_total: 5 } }), false);
    assert.equal(bellWatcher(bell, environment({ stored: 'x' }))({ detail: { unread_total: 5 } }), false, 'A damaged value is a fresh baseline.');
    const reduced = environment({ stored: '2', reduced: true });
    assert.equal(bellWatcher(bell, reduced)({ detail: { unread_total: 5 } }), false);
    assert.equal(reduced.storage.get('caesar-bell-unread:/staff/notifications'), '5');
    const blocked = bellWatcher(bell, environment({ storageFails: true }));
    assert.equal(blocked({ detail: { unread_total: 1 } }), false);
    assert.equal(blocked({ detail: { unread_total: 2 } }), true);
});

test('a flashed confirmation gets one labelled close button and hides only when it is used', () => {
    const documentRef = fakeDocument();
    const content = element('main', documentRef);
    documentRef.byId.content = content;
    const alert = element('div', documentRef);
    alert.setAttribute('data-dismiss-label', 'Dismiss message');
    dismissible(alert, documentRef);
    dismissible(alert, documentRef);
    const buttons = alert.children.filter(child => typeof child === 'object');
    assert.equal(buttons.length, 1);
    const [button] = buttons;
    assert.equal(button.type, 'button');
    assert.equal(button.getAttribute('aria-label'), 'Dismiss message');
    assert.equal(button.children[0].getAttribute('aria-hidden'), 'true');
    assert.equal(alert.hidden, false, 'Nothing closes on its own.');
    button.click();
    assert.equal(alert.hidden, true);
    assert.equal(documentRef.focused, content, 'Focus moves to the content instead of being lost.');

    const unlabelled = element('div', documentRef);
    dismissible(unlabelled, documentRef);
    assert.equal(unlabelled.children.length, 0);
});
