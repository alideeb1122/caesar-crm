const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

// The entry-correction form reuses visa-request-choices.js with only the head-selected catalog controls. Selected choice
// inputs carry data-keep-empty; unselected ones have no name and no combo, so the script must never change them.
class FakeElement extends EventTarget {
    constructor(props = {}) {
        super();
        Object.assign(this, { hidden: false, disabled: false, required: false, value: '', id: '', children: [], dataset: {}, attributes: new Map(), parts: {}, ownText: '' }, props);
        this.classList = { add() {}, remove() {} };
    }
    get textContent() { return this.ownText; }
    set textContent(value) { this.ownText = String(value); this.children = []; }
    appendChild(child) { this.children.push(child); return child; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
    removeAttribute(name) { this.attributes.delete(name); }
    querySelector(selector) { return this.parts[selector] || null; }
}

const flush = () => new Promise(resolve => setImmediate(resolve));

function page({ selected = ['country', 'supplier'], modeSelected = false } = {}) {
    const byId = {};
    const hidden = (name, value, keep) => {
        byId['request-' + name] = new FakeElement({ id: 'request-' + name, value, dataset: keep ? { keepEmpty: '' } : {} });
        return byId['request-' + name];
    };
    hidden('request_mode', 'visa', modeSelected);
    const fields = { country: 'country_id', type: 'visa_type_id', service: 'service_id', supplier: 'supplier_id' };
    const values = { country: '3', type: '5', service: '', supplier: '8' };
    for (const [kind, name] of Object.entries(fields)) hidden(name, values[kind], selected.includes(kind));
    const combos = selected.map(kind => {
        const element = new FakeElement({ dataset: { combo: kind, field: fields[kind], min: kind === 'supplier' ? '2' : '0' } });
        element.parts = {
            '[data-combo-input]': new FakeElement({ value: 'chosen' }), '[data-combo-list]': new FakeElement({ hidden: true }),
            '[data-combo-status]': new FakeElement(), '[data-combo-more]': new FakeElement({ hidden: true }),
        };
        return element;
    });
    const modes = modeSelected ? ['visa', 'service', 'other'].map(mode => new FakeElement({ dataset: { mode } })) : [];
    const root = new FakeElement({ hidden: true, dataset: { optionsUrl: '/staff/visa/requests/options', locale: 'ar', messages: '{}' } });
    root.querySelectorAll = selector => selector === '[data-combo]' ? combos : selector === '[data-mode]' ? modes : [];
    root.querySelector = () => null;
    // The correction form has no route or custom-supplier wrappers: those values are only edited when selected, as plain fields.
    const form = new FakeElement();
    form.querySelectorAll = () => [];
    form.querySelector = () => null;
    const document = new EventTarget();
    Object.assign(document, {
        querySelector: selector => ({ '[data-visa-request-choices]': root, 'form[data-visa-request-form]': form })[selector] || null,
        getElementById: id => byId[id] || null,
        createElement: () => new FakeElement(),
    });
    const calls = [];
    const fetch = url => new Promise(resolve => calls.push({ url: new URL(url), respond: (status, body) => resolve({ status, json: async () => body }) }));
    let timers = [];
    runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-request-choices.js'), 'utf8'), {
        document, window: { location: { href: 'https://crm.example.test/staff/visa/requests/VIS-000001/correction' } }, fetch, AbortController, URL, Event,
        setTimeout: callback => { timers.push(callback); return timers.length; }, clearTimeout: () => {},
    });
    const combo = kind => combos.find(element => element.dataset.combo === kind);
    const type = (kind, value) => { const input = combo(kind).parts['[data-combo-input]']; input.value = value; input.dispatchEvent(new Event('input')); };
    const tick = () => { const pending = timers; timers = []; for (const callback of pending) callback(); };

    return { root, byId, combo, modes, type, tick, calls };
}

test('a selected choice that is emptied stays enabled so the clear is posted', () => {
    const p = page();
    assert.equal(p.root.hidden, false);
    p.type('supplier', 'x');
    assert.equal(p.byId['request-supplier_id'].value, '');
    assert.equal(p.byId['request-supplier_id'].disabled, false, 'A selected nullable choice is posted empty, not dropped.');
});

test('changing a selected country never rewrites an unselected type, and dependent lookups use the context country', async () => {
    const p = page({ selected: ['country', 'service'] });
    p.type('country', 'Ir');
    assert.equal(p.byId['request-country_id'].value, '');
    assert.equal(p.byId['request-country_id'].disabled, false);
    assert.equal(p.byId['request-visa_type_id'].value, '5', 'The unselected type is not mutated; the server reports the conflict instead.');
    p.tick();
    p.calls[0].respond(200, { items: [{ id: 9, name_ar: 'العراق', name_en: 'Iraq' }], page: 1, last_page: 1, total: 1 });
    await flush();
    p.combo('country').parts['[data-combo-list]'].children[0].dispatchEvent(new Event('click'));
    assert.equal(p.byId['request-country_id'].value, '9');
    p.type('service', 'نق');
    p.tick();
    assert.equal(p.calls[1].url.searchParams.get('country_id'), '9');
});

test('without a selected country the type lookup uses the approved country from the nameless context field', () => {
    const p = page({ selected: ['type'] });
    p.type('type', 'سي');
    p.tick();
    assert.equal(p.calls[0].url.searchParams.get('kind'), 'type');
    assert.equal(p.calls[0].url.searchParams.get('country_id'), '3');
    assert.equal(p.byId['request-country_id'].value, '3');
});

test('a selected mode change clears only a selected inapplicable choice and keeps it postable', () => {
    const p = page({ selected: ['type'], modeSelected: true });
    p.modes[2].dispatchEvent(new Event('click'));
    assert.equal(p.byId['request-request_mode'].value, 'other');
    assert.equal(p.byId['request-visa_type_id'].value, '');
    assert.equal(p.byId['request-visa_type_id'].disabled, false);
    assert.equal(p.byId['request-supplier_id'].value, '8', 'Unselected values never change.');
});
