const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

class Element extends EventTarget {
    constructor(attributes = {}) { super(); this.value = ''; this.hidden = false; this.disabled = false; this.required = false; this.attributes = attributes; this.dataset = {}; this.textContent = ''; }
    getAttribute(name) { return this.attributes[name] ?? null; }
    change(value) { this.value = value; this.dispatchEvent(new Event('change')); }
}

const labels = {
    en: {labelAny:'Customer or agency name', labelRegularCustomer:'Customer name', labelAgency:'Agency name'},
    ar: {labelAny:'اسم العميل أو الوكالة', labelRegularCustomer:'اسم العميل', labelAgency:'اسم الوكالة'},
};

function render({payment = '', location = '', customer = '', invalid = false, locale = 'en'} = {}) {
    const elements = {
        'request-payment_status': Object.assign(new Element(), {value: payment}),
        'request-cash_location': Object.assign(new Element({'aria-invalid': invalid ? 'true' : 'false'}), {value: location}),
        'request-customer_type': Object.assign(new Element(), {value: customer}),
    };
    const cell = new Element();
    const label = new Element();
    label.dataset = {...labels[locale]};
    label.textContent = labels[locale].labelAny;
    const document = {
        getElementById: id => elements[id] ?? null,
        querySelector: selector => ({'[data-cash-location]': cell, '[data-customer-name-label]': label})[selector] ?? null,
    };
    const window = new EventTarget();
    runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-request-payment.js'), 'utf8'), {document, window});
    return {payment: elements['request-payment_status'], location: elements['request-cash_location'], customer: elements['request-customer_type'], cell, label, window};
}

test('cash shows, enables and requires the location; switching away disables it but keeps the value for restore', () => {
    const page = render({payment: 'cash_customer', location: 'erbil'});
    assert.deepEqual([page.cell.hidden, page.location.disabled, page.location.required], [false, false, true]);
    page.payment.change('on_account');
    // A disabled control is not submitted, so on account never posts a location.
    assert.deepEqual([page.cell.hidden, page.location.disabled, page.location.required], [true, true, false]);
    assert.equal(page.location.value, 'erbil');
    page.payment.change('cash_customer');
    assert.deepEqual([page.cell.hidden, page.location.disabled, page.location.required, page.location.value], [false, false, true, 'erbil']);
    page.payment.change('');
    assert.deepEqual([page.cell.hidden, page.location.disabled, page.location.required], [true, true, false]);
});

test('an initial server error keeps the location visible and focusable until the payment is changed', () => {
    const page = render({payment: 'on_account', location: 'uae', invalid: true});
    assert.deepEqual([page.cell.hidden, page.location.disabled, page.location.required], [false, false, false]);
    page.payment.change('on_account');
    assert.deepEqual([page.cell.hidden, page.location.disabled], [true, true]);
    const blank = render();
    assert.deepEqual([blank.cell.hidden, blank.location.disabled], [true, true]);
});

for (const locale of ['ar', 'en']) {
    test(`customer type changes only the name label (${locale})`, () => {
        const page = render({customer: 'agency', locale});
        assert.equal(page.label.textContent, labels[locale].labelAgency);
        page.customer.change('regular_customer');
        assert.equal(page.label.textContent, labels[locale].labelRegularCustomer);
        page.customer.change('');
        assert.equal(page.label.textContent, labels[locale].labelAny);
        page.customer.change('forged_value');
        assert.equal(page.label.textContent, labels[locale].labelAny);
    });
}

test('the script tolerates a page without the payment controls', () => {
    assert.doesNotThrow(() => runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-request-payment.js'), 'utf8'), {
        document: {getElementById: () => null, querySelector: () => null},
    }));
});

test('browser-restored payment and customer values resynchronize on pageshow without clearing the location', () => {
    const page = render({payment: 'cash_customer', location: 'erbil', customer: 'regular_customer'});
    page.payment.value = 'on_account';
    page.customer.value = 'agency';
    page.window.dispatchEvent(new Event('pageshow'));
    assert.deepEqual([page.cell.hidden, page.location.disabled, page.location.required], [true, true, false]);
    assert.equal(page.label.textContent, labels.en.labelAgency);
    page.payment.value = 'cash_customer';
    page.window.dispatchEvent(new Event('pageshow'));
    assert.deepEqual([page.cell.hidden, page.location.disabled, page.location.required, page.location.value], [false, false, true, 'erbil']);
});
