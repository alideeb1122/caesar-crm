const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

class FakeElement extends EventTarget {
    constructor(tag = 'div', props = {}) {
        super();
        this.tag = tag;
        this.hidden = false;
        this.children = [];
        this.dataset = {};
        this.attributes = new Map();
        this.classes = new Set();
        this.ownText = '';
        Object.assign(this, props);
        this.classList = { add: name => this.classes.add(name), remove: name => this.classes.delete(name) };
    }
    get textContent() { return this.ownText + this.children.map(child => child.textContent).join(''); }
    set textContent(value) { this.ownText = String(value); this.children = []; }
    appendChild(child) { this.children.push(child); return child; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
}

// controls: which of sale_amount, cost_amount and currency_code are on the page; fixed: the block's read-only context values.
function fixture({ controls = ['sale_amount', 'cost_amount', 'currency_code'], fixed = {} } = {}) {
    const output = new FakeElement('output', { ownText: '—' });
    const loss = new FakeElement('p', { hidden: true });
    const lossText = new FakeElement('span');
    lossText.dataset.template = 'Loss of :amount: cost exceeds sale.';
    const block = new FakeElement('div');
    Object.assign(block.dataset, fixed);
    block.querySelector = selector => ({ '[data-profit]': output, '[data-profit-loss]': loss, '[data-profit-loss-text]': lossText })[selector] || null;
    const byId = {};
    for (const name of controls) byId['request-' + name] = new FakeElement(name === 'currency_code' ? 'select' : 'input', { value: '' });
    const document = {
        querySelector: selector => selector === '[data-profit-block]' ? block : null,
        getElementById: id => byId[id] || null,
        createElement: tag => new FakeElement(tag),
    };
    runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-request-profit.js'), 'utf8'), { document, window: new EventTarget(), BigInt });
    const set = (field, value) => {
        byId['request-' + field].value = value;
        byId['request-' + field].dispatchEvent(new Event(field === 'currency_code' ? 'change' : 'input'));
        return output.textContent;
    };

    return { output, loss, lossText, set };
}

test('live profit is exact BigInt thousandths, shown only when both amounts match the server format, and never posted', () => {
    const { output, set } = fixture();
    assert.equal(output.textContent, '—');
    assert.equal(set('sale_amount', '0.3'), '—', 'Nothing is calculated until both amounts are valid.');
    assert.equal(set('cost_amount', '0.1'), '0.200');
    assert.equal(set('currency_code', 'USD'), '0.200 USD');
    assert.equal(set('sale_amount', '999999999999999.999'), '999999999999999.899 USD');
    assert.equal(set('cost_amount', '999999999999999.999'), '0.000 USD');
    assert.equal(set('sale_amount', '0'), '-999999999999999.999 USD', 'A loss is shown as is; no rule is applied.');
    for (const invalid of ['1,5', '1.2345', '01', '-1', '1e3', ' 1', '1.', '.5', '1000000000000000']) {
        assert.equal(set('sale_amount', invalid), '—', invalid);
    }
    assert.equal(set('sale_amount', '100.5'), '-999999999999899.499 USD');
});

test('a loss gets a worded warning with the exact positive amount and currency; break-even and profit clear it', () => {
    const { output, loss, lossText, set } = fixture();
    set('currency_code', 'IQD');
    set('sale_amount', '100');
    assert.equal(set('cost_amount', '115.5'), '-15.500 IQD');
    assert.equal(loss.hidden, false);
    assert.equal(lossText.textContent, 'Loss of 15.500 IQD: cost exceeds sale.');
    const figure = lossText.children[1];
    assert.equal(figure.tag, 'bdi');
    assert.equal(figure.getAttribute('dir'), 'ltr', 'The amount is isolated inside Arabic text.');
    assert.equal(output.classes.has('text-danger'), true);
    assert.equal(set('cost_amount', '100'), '0.000 IQD');
    assert.equal(loss.hidden, true, 'Break-even is not a loss.');
    assert.equal(lossText.textContent, '');
    assert.equal(output.classes.has('text-danger'), false);
    set('cost_amount', '115.5');
    assert.equal(set('sale_amount', 'x'), '—');
    assert.equal(loss.hidden, true, 'No warning without two valid amounts.');
});

test('correction and change forms use read-only context values for the amount or currency that is not editable', () => {
    const page = fixture({ controls: ['cost_amount'], fixed: { fixedSaleAmount: '50.000', fixedCurrencyCode: 'USD' } });
    assert.equal(page.output.textContent, '—', 'The editable cost starts empty in this fixture.');
    assert.equal(page.set('cost_amount', '60'), '-10.000 USD');
    assert.equal(page.lossText.textContent, 'Loss of 10.000 USD: cost exceeds sale.');
    assert.equal(page.set('cost_amount', '20.25'), '29.750 USD');
    assert.equal(page.loss.hidden, true);
});
