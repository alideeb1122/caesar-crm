const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

// Minimal DOM boundary: attribute selectors only ([a] and [a="v"]), text content and the properties the script toggles.
class FakeElement extends EventTarget {
    constructor(tag, attributes = {}, children = []) {
        super();
        this.tag = tag;
        this.attributes = new Map(Object.entries(attributes));
        this.children = children;
        this.hidden = false;
        this.disabled = false;
        this.required = false;
        this.checked = false;
        this.value = '';
        this.ownText = '';
        this.validationMessage = '';
        this.classes = new Set();
        this.classList = { add: name => this.classes.add(name), remove: name => this.classes.delete(name) };
    }
    get textContent() { return this.ownText + this.children.map(child => child.textContent).join(''); }
    set textContent(value) { this.ownText = String(value); this.children = []; }
    appendChild(child) { this.children.push(child); return child; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
    setCustomValidity(text) { this.validationMessage = text; }
    matches(selector) {
        const [, name, value] = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(selector);
        return this.attributes.has(name) && (value === undefined || this.attributes.get(name) === value);
    }
    querySelectorAll(selector) {
        return this.children.flatMap(child => (child.matches(selector) ? [child] : []).concat(child.querySelectorAll(selector)));
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
}

const el = (tag, attributes = {}, children = []) => new FakeElement(tag, attributes, children);

function fixture(initial = {}) {
    const controls = {};
    const control = (name, tag = 'input') => (controls[name] = el(tag, { name }));
    const categories = ['adult', 'child', 'infant'].map(category => el('fieldset', { 'data-ticket-category': category }, [
        control(category + '_unit_sale_amount'), control(category + '_unit_cost_amount'),
        el('output', { 'data-ticket-line': category + '-sale' }), el('output', { 'data-ticket-line': category + '-cost' }),
    ]));
    const root = el('div', {
        'data-ticket-finance': '', 'data-message-operation': 'Choose operation.', 'data-message-mode': 'Choose mode.',
        'data-message-incomplete': 'Incomplete.', 'data-message-money': 'Bad amount.', 'data-message-count': 'Bad count.',
        'data-message-passengers': 'No passengers.', 'data-message-overflow': 'Totals too large.',
    }, [
        control('operation_type', 'select'), control('currency', 'select'),
        control('adult_count'), control('child_count'), control('infant_count'),
        el('fieldset', { 'data-ticket-branch': 'ordinary' }, [
            control('fare_mode', 'select'),
            el('fieldset', { 'data-ticket-fare-branch': 'total_only' }, [control('total_sale_amount'), control('total_cost_amount')]),
            el('fieldset', { 'data-ticket-fare-branch': 'per_category' }, [
                ...categories, el('output', { 'data-ticket-total': 'sale' }), el('output', { 'data-ticket-total': 'cost' }),
            ]),
        ]),
        el('fieldset', { 'data-ticket-branch': 'refund' }, [control('refund_to_customer'), control('refund_from_supplier')]),
        el('output', { 'data-ticket-result': '' }), el('p', { 'data-ticket-hint': '' }),
        el('div', { 'data-ticket-loss': '' }, [el('span', { 'data-ticket-loss-text': '', 'data-template': 'Loss of :amount: sale below cost.' })]),
        el('div', { 'data-ticket-confirmation': '' }, [control('loss_confirmed')]),
    ]);
    for (const [name, value] of Object.entries(initial)) {
        if (name === 'loss_confirmed') controls[name].checked = value;
        else controls[name].value = value;
    }
    const document = { querySelector: selector => root.matches(selector) ? root : root.querySelector(selector), createElement: tag => el(tag) };
    runInNewContext(readFileSync(join(__dirname, '../../public/js/reservation-ticket-finance.js'), 'utf8'), { document, window: new EventTarget(), BigInt });
    const part = name => root.querySelector('[data-ticket-' + name + ']');
    const set = values => {
        for (const [name, value] of Object.entries(values)) {
            controls[name].value = value;
            controls[name].dispatchEvent(new Event(controls[name].tag === 'select' ? 'change' : 'input'));
        }
        return part('result').textContent;
    };
    const branch = (kind, value) => root.querySelector('[data-ticket-' + kind + '="' + value + '"]');

    return { root, controls, set, part, branch, hint: () => part('hint').textContent };
}

const ordinaryTotals = { operation_type: 'issued', currency: 'USD', adult_count: '1', child_count: '0', infant_count: '0', fare_mode: 'total_only' };

test('an ordinary loss shows words and the positive amount with currency in an isolated figure, and a required confirmation', () => {
    const page = fixture();
    page.set({ ...ordinaryTotals, currency: 'IQD', total_sale_amount: '100', total_cost_amount: '115.5' });
    assert.equal(page.part('result').textContent, '-15.500 IQD');
    assert.equal(page.part('result').classes.has('text-danger-emphasis'), true);
    assert.equal(page.part('loss').hidden, false);
    assert.equal(page.part('loss-text').textContent, 'Loss of 15.500 IQD: sale below cost.');
    const figure = page.part('loss-text').children[1].children[0];
    assert.equal(figure.tag, 'bdi');
    assert.equal(figure.getAttribute('dir'), 'ltr');
    const box = page.controls.loss_confirmed;
    assert.equal(page.part('confirmation').hidden, false);
    assert.equal(box.disabled, false);
    assert.equal(box.required, true);
    box.checked = true;
    assert.equal(page.set({ total_cost_amount: '100' }), '0.000 IQD', 'Break-even is not a loss.');
    assert.equal(page.part('loss').hidden, true);
    assert.equal(page.part('confirmation').hidden, true);
    assert.equal(box.disabled, true);
    assert.equal(box.required, false);
    assert.equal(box.checked, false);
    for (const operation of ['change', 'split']) {
        page.set({ operation_type: operation, total_cost_amount: '100.001' });
        assert.equal(box.required, true, operation);
    }
});

test('any financial source change resets the confirmation, but the restored first render keeps it', () => {
    const page = fixture({ ...ordinaryTotals, total_sale_amount: '10', total_cost_amount: '20', loss_confirmed: true });
    const box = page.controls.loss_confirmed;
    assert.equal(page.part('result').textContent, '-10.000 USD');
    assert.equal(box.checked, true, 'A submitted confirmation survives the initial preview.');
    for (const change of [{ total_cost_amount: '21' }, { currency: 'AED' }, { operation_type: 'change' }, { adult_count: '2' }]) {
        box.checked = true;
        page.set(change);
        assert.equal(box.checked, false, JSON.stringify(change));
        assert.equal(box.required, true);
    }
});

test('a negative refund is shown as entered and never asks for the ordinary confirmation', () => {
    const page = fixture({ ...ordinaryTotals, total_sale_amount: '10', total_cost_amount: '20', loss_confirmed: true });
    assert.equal(page.set({ operation_type: 'full_refund', refund_to_customer: '80', refund_from_supplier: '50.25' }), '-29.750 USD');
    assert.equal(page.part('loss').hidden, true);
    assert.equal(page.part('confirmation').hidden, true);
    assert.equal(page.controls.loss_confirmed.disabled, true);
    assert.equal(page.controls.loss_confirmed.required, false);
    assert.equal(page.controls.loss_confirmed.checked, false);
    assert.equal(page.part('result').classes.has('text-danger-emphasis'), false);
    assert.equal(page.set({ operation_type: 'partial_refund', refund_to_customer: '40' }), '10.250 USD');
});

test('per category multiplies exact thousandths per active row and sums them; bounds and overflow give no figure', () => {
    const page = fixture();
    page.set({ ...ordinaryTotals, fare_mode: 'per_category', adult_count: '3', child_count: '1' });
    assert.equal(page.hint(), 'Incomplete.');
    page.set({ adult_unit_sale_amount: '0.1', adult_unit_cost_amount: '0.2', child_unit_sale_amount: '0.2', child_unit_cost_amount: '0.1' });
    assert.equal(page.part('result').textContent, '-0.200 USD');
    assert.equal(page.root.querySelector('[data-ticket-line="adult-sale"]').textContent, '0.300 USD');
    assert.equal(page.root.querySelector('[data-ticket-line="adult-cost"]').textContent, '0.600 USD');
    assert.equal(page.root.querySelector('[data-ticket-total="sale"]').textContent, '0.500 USD');
    assert.equal(page.root.querySelector('[data-ticket-total="cost"]').textContent, '0.700 USD');
    assert.equal(page.root.querySelector('[data-ticket-line="infant-sale"]').textContent, '—', 'A zero-count row has no line.');
    assert.equal(page.branch('category', 'infant').hidden, true);
    assert.equal(page.branch('category', 'infant').disabled, true);
    page.set({ infant_unit_sale_amount: 'junk' });
    assert.equal(page.part('result').textContent, '-0.200 USD', 'A closed row is ignored, as on the server.');

    page.set({ adult_count: '1', child_count: '0', adult_unit_sale_amount: '999999999999999.999', adult_unit_cost_amount: '0' });
    assert.equal(page.part('result').textContent, '999999999999999.999 USD');
    page.set({ adult_count: '2' });
    assert.equal(page.part('result').textContent, '—');
    assert.equal(page.hint(), 'Totals too large.');
    page.set({ adult_count: '1', child_count: '1', child_unit_sale_amount: '0.001', child_unit_cost_amount: '0' });
    assert.equal(page.hint(), 'Totals too large.', 'The sum overflows even when each line fits.');
    page.set({ child_unit_sale_amount: '0' });
    assert.equal(page.part('result').textContent, '999999999999999.999 USD');
    page.set({ adult_unit_sale_amount: '1000000000000000' });
    assert.equal(page.hint(), 'Bad amount.', 'Sixteen whole digits are outside the amount bound.');
    page.set({ adult_unit_sale_amount: '1', adult_count: '1000000000000000000' });
    assert.equal(page.hint(), 'Bad count.', 'Nineteen-digit counts are outside the count bound.');
    page.set({ adult_count: '0', child_count: '0' });
    assert.equal(page.hint(), 'No passengers.');
});

test('negative or malformed amounts clear the figure and a stale loss, explain inline and mark the field invalid', () => {
    const page = fixture();
    page.set({ ...ordinaryTotals, total_sale_amount: '5', total_cost_amount: '9' });
    assert.equal(page.part('loss').hidden, false);
    for (const invalid of ['-1', '1,5', '1.2345', '01', '1e3', ' 1', '.5', '1.', '1\n']) {
        assert.equal(page.set({ total_sale_amount: invalid }), '—', invalid);
        assert.equal(page.hint(), 'Bad amount.', invalid);
        assert.equal(page.controls.total_sale_amount.validationMessage, 'Bad amount.', invalid);
        assert.equal(page.part('loss').hidden, true, invalid);
        assert.equal(page.controls.loss_confirmed.required, false, invalid);
    }
    assert.equal(page.set({ total_sale_amount: '' }), '—');
    assert.equal(page.hint(), 'Incomplete.');
    assert.equal(page.controls.total_sale_amount.validationMessage, '');
    page.set({ total_sale_amount: '9', adult_count: '-2' });
    assert.equal(page.hint(), 'Bad count.');
    assert.equal(page.controls.adult_count.validationMessage, 'Bad count.');
    page.set({ adult_count: '1', refund_to_customer: '-3' });
    assert.equal(page.controls.refund_to_customer.validationMessage, 'Bad amount.');
    assert.equal(page.set({ currency: '' }), '—', 'No figure without a currency.');
    assert.equal(page.hint(), 'Incomplete.');
});

test('refund preview also requires valid passenger counts before showing a result', () => {
    const page = fixture({ ...ordinaryTotals, operation_type: 'partial_refund', refund_to_customer: '80', refund_from_supplier: '50' });
    assert.equal(page.part('result').textContent, '-30.000 USD');
    for (const [value, issue] of [['', 'Incomplete.'], ['-1', 'Bad count.'], ['1\n', 'Bad count.'], ['0', 'No passengers.']]) {
        assert.equal(page.set({ adult_count: value }), '—');
        assert.equal(page.hint(), issue);
        assert.equal(page.controls.loss_confirmed.required, false);
    }
    assert.equal(page.set({ adult_count: '1' }), '-30.000 USD');
});

test('only the branches for the chosen operation and fare entry stay visible and enabled', () => {
    const page = fixture();
    const state = (kind, value) => [page.branch(kind, value).hidden, page.branch(kind, value).disabled];
    assert.deepEqual(state('branch', 'ordinary'), [true, true]);
    assert.deepEqual(state('branch', 'refund'), [true, true]);
    assert.equal(page.hint(), 'Choose operation.');
    page.set({ operation_type: 'split' });
    assert.deepEqual(state('branch', 'ordinary'), [false, false]);
    assert.deepEqual(state('branch', 'refund'), [true, true]);
    assert.deepEqual(state('fare-branch', 'total_only'), [true, true]);
    assert.equal(page.hint(), 'Choose mode.');
    page.set({ fare_mode: 'total_only' });
    assert.deepEqual(state('fare-branch', 'total_only'), [false, false]);
    assert.deepEqual(state('fare-branch', 'per_category'), [true, true]);
    page.set({ fare_mode: 'per_category', child_count: '' });
    assert.deepEqual(state('fare-branch', 'per_category'), [false, false]);
    assert.deepEqual(state('category', 'child'), [false, false], 'An unfinished count keeps its rates reachable.');
    page.set({ operation_type: 'partial_refund' });
    assert.deepEqual(state('branch', 'ordinary'), [true, true]);
    assert.deepEqual(state('branch', 'refund'), [false, false]);
});

test('a page without the component is left alone', () => {
    const document = { querySelector: () => null, createElement: () => { throw new Error('unused'); } };
    assert.doesNotThrow(() => runInNewContext(readFileSync(join(__dirname, '../../public/js/reservation-ticket-finance.js'), 'utf8'), { document, window: new EventTarget(), BigInt }));
});
