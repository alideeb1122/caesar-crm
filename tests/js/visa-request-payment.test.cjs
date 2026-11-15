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

// A native select as the browser keeps it: real child options (only those are listed), optgroups from the server markup,
// and a value that falls back to '' when no listed option carries it.
class Select extends Element {
    constructor(attributes, value, groups) {
        super(attributes);
        this.groups = groups;
        this.children = [option('', 'Choose'), ...Object.values(groups).flat()];
        this.selected = value;
    }
    get options() { return this.children; }
    get value() { return this.children.some(item => item.value === this.selected) ? this.selected : ''; }
    set value(value) { this.selected = value; }
    querySelectorAll(selector) {
        assert.equal(selector, 'optgroup[data-location]');
        return Object.entries(this.groups).map(([location, children]) => ({dataset: {location}, children}));
    }
    replaceChildren(...children) { this.children = children; }
}
function option(value, textContent) { return Object.assign(new Element(), {value, textContent}); }

const methodGroups = () => ({syria: [option('cash', 'Cash'), option('transfer', 'Transfer/hawala')], erbil: [option('cash', 'Cash'), option('transfer', 'Transfer/hawala')],
    uae: [option('cash', 'UAE cash'), option('bank', 'UAE bank')]});
const channelGroups = () => ({syria: [option('sham_cash', 'Sham Cash'), option('hawala', 'Hawala')], erbil: [option('fib', 'FIB'), option('super_qi', 'Super Qi'), option('hawala', 'Hawala')]});

function renderDetail({payment = '', location = '', method = '', channel = '', invalidMethod = false} = {}) {
    const elements = {
        'request-payment_status': Object.assign(new Element(), {value: payment}),
        'request-cash_location': Object.assign(new Element(), {value: location}),
        'request-cash_method': new Select({'aria-invalid': invalidMethod ? 'true' : 'false'}, method, methodGroups()),
        'request-cash_channel': new Select({}, channel, channelGroups()),
    };
    const cells = {'[data-cash-location]': new Element(), '[data-cash-method]': new Element(), '[data-cash-channel]': new Element()};
    const window = new EventTarget();
    runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-request-payment.js'), 'utf8'), {
        document: {getElementById: id => elements[id] ?? null, querySelector: selector => cells[selector] ?? null, createElement: () => new Element()}, window,
    });
    const usable = select => select.options.filter(item => item.value !== '').map(item => item.value);
    const labels = select => select.options.filter(item => item.value !== '').map(item => item.textContent);
    return {payment: elements['request-payment_status'], location: elements['request-cash_location'], method: elements['request-cash_method'],
        channel: elements['request-cash_channel'], methodCell: cells['[data-cash-method]'], channelCell: cells['[data-cash-channel]'], usable, labels};
}

test('each location lists only its own options with its own labels, and the placeholder stays first', () => {
    const page = renderDetail({payment: 'cash_customer'});
    const expected = {
        syria: [['cash', 'transfer'], ['Cash', 'Transfer/hawala'], ['sham_cash', 'hawala']],
        erbil: [['cash', 'transfer'], ['Cash', 'Transfer/hawala'], ['fib', 'super_qi', 'hawala']],
        uae: [['cash', 'bank'], ['UAE cash', 'UAE bank'], []],
    };
    for (const [place, [methods, labels, channels]] of Object.entries(expected)) {
        page.location.change(place);
        assert.deepEqual(page.usable(page.method), methods, place);
        assert.deepEqual(page.labels(page.method), labels, place);
        assert.deepEqual(page.usable(page.channel), channels, place);
        assert.equal(page.method.options[0].value, '');
    }
});

test('a method or channel the new location does not offer is reset; one it offers is kept', () => {
    const page = renderDetail({payment: 'cash_customer', location: 'uae', method: 'bank'});
    assert.equal(page.method.value, 'bank');
    page.location.change('syria');
    assert.equal(page.method.value, '', 'UAE bank is not a Syria method.');
    page.method.change('cash');
    page.location.change('uae');
    assert.equal(page.method.value, 'cash', 'Cash is offered in the UAE too (as UAE cash).');
    page.location.change('erbil');
    page.method.change('transfer');
    page.channel.change('super_qi');
    page.location.change('syria');
    assert.deepEqual([page.method.value, page.channel.value], ['transfer', '']);
    page.channel.change('hawala');
    page.location.change('erbil');
    assert.deepEqual([page.method.value, page.channel.value], ['transfer', 'hawala'], 'Hawala is offered in both places.');
});
test('cash detail opens step by step and lists only the chosen location options', () => {
    const page = renderDetail();
    assert.deepEqual([page.methodCell.hidden, page.method.disabled, page.channelCell.hidden, page.channel.disabled], [true, true, true, true]);
    page.payment.change('cash_customer');
    assert.deepEqual([page.methodCell.hidden, page.channelCell.hidden], [true, true]);
    page.location.change('syria');
    assert.deepEqual([page.methodCell.hidden, page.method.required, page.channelCell.hidden], [false, true, true]);
    assert.deepEqual(page.usable(page.method), ['cash', 'transfer']);
    page.method.change('transfer');
    assert.deepEqual([page.channelCell.hidden, page.channel.disabled, page.channel.required], [false, false, true]);
    assert.deepEqual(page.usable(page.channel), ['sham_cash', 'hawala']);
    page.channel.change('sham_cash');
    page.location.change('erbil');
    // Sham Cash is not an Erbil channel, so it is cleared; transfer still applies.
    assert.deepEqual([page.method.value, page.channel.value], ['transfer', '']);
    assert.deepEqual(page.usable(page.channel), ['fib', 'super_qi', 'hawala']);
    page.location.change('uae');
    assert.deepEqual(page.usable(page.method), ['cash', 'bank']);
    assert.deepEqual([page.method.value, page.channelCell.hidden, page.channel.disabled], ['', true, true]);
    page.method.change('bank');
    assert.equal(page.channelCell.hidden, true);
});

test('on account never posts cash detail, and switching back to cash restores it', () => {
    const page = renderDetail({payment: 'cash_customer', location: 'erbil', method: 'transfer', channel: 'fib'});
    assert.deepEqual([page.methodCell.hidden, page.channelCell.hidden], [false, false]);
    page.payment.change('on_account');
    assert.deepEqual([page.method.disabled, page.channel.disabled, page.method.required, page.channel.required], [true, true, false, false]);
    page.payment.change('cash_customer');
    assert.deepEqual([page.method.value, page.channel.value, page.channel.disabled], ['transfer', 'fib', false]);
});

test('a server error keeps the method visible until the payment group is changed', () => {
    const page = renderDetail({payment: 'on_account', method: 'cash', invalidMethod: true});
    assert.deepEqual([page.methodCell.hidden, page.method.disabled], [false, false]);
    page.payment.change('on_account');
    assert.deepEqual([page.methodCell.hidden, page.method.disabled], [true, true]);
});