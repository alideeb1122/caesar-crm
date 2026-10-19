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
        this.style = {};
        this.attributes = new Map();
        this.classes = new Set();
        this.ownText = '';
        Object.assign(this, props);
        this.classList = { add: name => this.classes.add(name), remove: name => this.classes.delete(name) };
    }
    get textContent() { return this.ownText + this.children.map(child => child.textContent).join(''); }
    set textContent(value) { this.ownText = String(value); this.children = []; }
    get firstElementChild() { return this.children[0]; }
    appendChild(child) { this.children.push(child); return child; }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; }
    removeAttribute(name) { this.attributes.delete(name); }
    matches(selector) { return selector === 'input, select, textarea' && ['input', 'select', 'textarea'].includes(this.tag); }
}

function fixture({ origin = 'https://crm.example.test', sendThrows = false, amounts = false } = {}) {
    const messages = {
        fixErrors: 'Fix', uncertain: 'Unknown outcome', session: 'Session ended', tooLarge: 'Too large', forbidden: 'Forbidden',
        network: 'Network', unexpected: 'Unexpected', progress: 'Sent :loaded of :total', saving: 'Saving, not scanned',
    };
    const form = new FakeElement('form', { action: origin + '/staff/visa/requests?lang=en', valid: true });
    form.dataset.messages = JSON.stringify(messages);
    form.checkValidity = () => form.valid;
    const bar = new FakeElement();
    bar.appendChild(new FakeElement());
    const parts = {
        '[data-submit-button]': new FakeElement('button', { disabled: false }), '[data-submit-label]': new FakeElement('span', { ownText: 'Submit request' }),
        '[data-submit-spinner]': new FakeElement('span', { hidden: true }), '[data-submit-icon]': new FakeElement('i'), '[data-submit-status]': new FakeElement('span'),
        '[data-upload-progress]': new FakeElement('div', { hidden: true }), '[data-upload-bar]': bar, '[data-upload-text]': new FakeElement('p'),
    };
    parts['[data-submit-button]'].dataset.busyLabel = 'Submitting…';
    const name = new FakeElement('input', { id: 'request-customer_name' });
    const files = new FakeElement('input', { id: 'request-attachments' });
    const containers = [['customer_name', 'request-customer_name'], ['attachments', 'request-attachments'], ['form', 'request-error-summary']].map(([field, target]) => {
        const container = new FakeElement('p', { hidden: true });
        container.dataset.errorFor = field;
        container.dataset.errorTarget = target;
        return container;
    });
    const amountFields = {
        'request-sale_amount': new FakeElement('input', { value: '' }), 'request-cost_amount': new FakeElement('input', { value: '' }),
        'request-currency_code': new FakeElement('select', { value: '' }),
    };
    if (amounts) parts['[data-profit]'] = new FakeElement('output', { ownText: '—' });
    form.querySelector = selector => parts[selector];
    form.querySelectorAll = selector => selector === '[data-error-for]' ? containers : [];
    // The local summary as drawn by a native 422 re-render (visible, with one item).
    const summary = new FakeElement('div', { hidden: false });
    const list = new FakeElement('ul');
    list.appendChild(new FakeElement('li', { ownText: 'Customer name: required' }));
    const intro = new FakeElement('p', { ownText: 'Fix' });
    summary.querySelector = selector => ({ '[data-error-list]': list, '[data-error-intro]': intro })[selector];
    const alertBox = new FakeElement('div', { hidden: true });
    let focused = null;
    for (const element of [summary, alertBox]) element.focus = () => { focused = element; };
    const byId = { 'request-error-summary': summary, 'request-form-alert': alertBox, 'request-customer_name': name, 'request-attachments': files, ...(amounts ? amountFields : {}) };
    const labels = { 'request-customer_name': new FakeElement('label', { ownText: ' Customer name ' }) };
    const document = {
        querySelectorAll: selector => selector === 'form[data-visa-request-form]' ? [form] : [],
        // A shared-shell summary appears earlier in the document; the script must never pick it.
        querySelector: selector => selector.startsWith('label[for="') ? labels[selector.slice(11, -2)] || null : selector === '[data-error-summary]' ? new FakeElement('div') : null,
        getElementById: id => byId[id] || null,
        createElement: tag => new FakeElement(tag),
    };
    const requests = [];
    class FakeXhr extends EventTarget {
        constructor() {
            super();
            this.upload = new EventTarget();
            this.headers = {};
            requests.push(this);
        }
        open(method, url) { this.method = method; this.url = url; }
        setRequestHeader(name, value) { this.headers[name] = value; }
        send(body) { if (sendThrows) throw new Error('send failed'); this.body = body; }
        respond(status, body) { this.status = status; this.responseText = typeof body === 'string' ? body : JSON.stringify(body); this.dispatchEvent(new Event('load')); }
    }
    class FakeFormData { constructor(source) { this.source = source; } }
    const assigned = [];
    const window = new EventTarget();
    window.location = { href: origin + '/staff/visa/requests/create?lang=en&stage=form', origin, assign: url => assigned.push(url) };
    runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-request-form.js'), 'utf8'), {
        document, window, XMLHttpRequest: FakeXhr, FormData: FakeFormData, URL,
    });
    const submit = () => { const event = new Event('submit', { cancelable: true }); form.dispatchEvent(event); return event; };
    const idle = () => {
        assert.equal(parts['[data-submit-button]'].disabled, false);
        assert.equal(parts['[data-submit-label]'].textContent, 'Submit request');
        assert.equal(parts['[data-upload-progress]'].hidden, true);
        assert.equal(form.getAttribute('aria-busy'), null);
    };
    return { form, parts, name, containers, summary, list, alertBox, requests, assigned, submit, idle, focused: () => focused, amountFields };
}

test('live profit is exact BigInt thousandths, shown only when both amounts match the server format, and never posted', () => {
    const page = fixture({ amounts: true });
    const output = page.parts['[data-profit]'];
    const set = (field, value) => {
        page.amountFields['request-' + field].value = value;
        page.amountFields['request-' + field].dispatchEvent(new Event(field === 'currency_code' ? 'change' : 'input'));
        return output.textContent;
    };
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

test('native 422 re-render can retry by XHR: the local summary is cleared, same form data is sent once and an absolute same-origin detail URL is followed', () => {
    const page = fixture();
    const event = page.submit();
    assert.equal(event.defaultPrevented, true);
    assert.equal(page.summary.hidden, true);
    assert.equal(page.list.children.length, 0);
    assert.equal(page.requests.length, 1);
    const request = page.requests[0];
    assert.equal(request.method, 'POST');
    assert.equal(request.url, 'https://crm.example.test/staff/visa/requests?lang=en');
    assert.equal(request.headers.Accept, 'application/json');
    assert.equal(request.body.source, page.form);
    assert.equal(page.parts['[data-submit-button]'].disabled, true);
    assert.equal(page.submit().defaultPrevented, true, 'A second submit while busy is blocked.');
    assert.equal(page.requests.length, 1);
    request.respond(201, { redirect: 'https://crm.example.test/staff/visa/requests/VIS-000001?lang=en' });
    assert.deepEqual(page.assigned, ['https://crm.example.test/staff/visa/requests/VIS-000001?lang=en']);
});

test('relative detail URLs are followed; external or unexpected URLs are refused as an unknown outcome', () => {
    const relative = fixture();
    relative.submit();
    relative.requests[0].respond(200, { redirect: '/staff/visa/requests/VIS-000042?lang=ar' });
    assert.deepEqual(relative.assigned, ['https://crm.example.test/staff/visa/requests/VIS-000042?lang=ar']);
    for (const redirect of ['https://evil.example/staff/visa/requests/VIS-000001', '//evil.example/staff/visa/requests/VIS-000001', '/staff/home', 'javascript:alert(1)']) {
        const page = fixture();
        page.submit();
        page.requests[0].respond(201, { redirect });
        assert.deepEqual(page.assigned, [], redirect);
        assert.equal(page.alertBox.textContent, 'Unexpected');
        assert.equal(page.alertBox.hidden, false);
        page.idle();
    }
});

test('real upload bytes drive progress; completion says saving, never clean or success', () => {
    const page = fixture();
    page.submit();
    const progress = new Event('progress');
    Object.assign(progress, { lengthComputable: true, loaded: 524288, total: 2097152 });
    page.requests[0].upload.dispatchEvent(progress);
    assert.equal(page.parts['[data-upload-bar]'].getAttribute('aria-valuenow'), '25');
    assert.equal(page.parts['[data-upload-bar]'].firstElementChild.style.width, '25%');
    assert.equal(page.parts['[data-upload-text]'].textContent, 'Sent 512 KB of 2.0 MB');
    page.requests[0].upload.dispatchEvent(new Event('load'));
    assert.equal(page.parts['[data-upload-text]'].textContent, 'Saving, not scanned');
    assert.deepEqual(page.assigned, []);
});

test('422 errors go inline and to the local linked summary with safe text and focus; the form stays editable', () => {
    const page = fixture();
    page.submit();
    page.requests[0].respond(422, { message: 'Fix these', errors: { customer_name: ['<b>Required</b>'], 'unknown_key': ['Not accepted'] } });
    page.idle();
    assert.equal(page.containers[0].hidden, false);
    assert.equal(page.containers[0].textContent, '<b>Required</b>');
    assert.equal(page.name.getAttribute('aria-invalid'), 'true');
    assert.equal(page.containers[2].textContent, 'Not accepted', 'Unknown keys fall back to the form-level container.');
    assert.equal(page.list.children.length, 2);
    assert.equal(page.list.children[0].children[0].href, '#request-customer_name');
    assert.equal(page.list.children[0].textContent, 'Customer name: <b>Required</b>');
    assert.equal(page.summary.hidden, false);
    assert.equal(page.focused(), page.summary);
});

test('503, 413, 401, 419 and 403 keep everything, show honest guidance and never resend automatically', () => {
    for (const [status, body, expected] of [[503, { message: 'Server says unknown' }, 'Server says unknown'], [503, 'not json', 'Unknown outcome'],
        [413, '', 'Too large'], [401, {}, 'Session ended'], [419, {}, 'Session ended'], [403, {}, 'Forbidden'], [500, {}, 'Unexpected']]) {
        const page = fixture();
        page.submit();
        page.requests[0].respond(status, body);
        assert.equal(page.alertBox.textContent, expected, String(status));
        assert.equal(page.focused(), page.alertBox);
        assert.equal(page.requests.length, 1);
        assert.deepEqual(page.assigned, []);
        page.idle();
    }
});

test('network failure and a synchronous send failure release the form with an unknown-outcome message', () => {
    const page = fixture();
    page.submit();
    page.requests[0].dispatchEvent(new Event('error'));
    assert.equal(page.alertBox.textContent, 'Network');
    page.idle();
    const broken = fixture({ sendThrows: true });
    assert.equal(broken.submit().defaultPrevented, true);
    assert.equal(broken.alertBox.textContent, 'Unexpected');
    broken.idle();
    assert.equal(broken.submit().defaultPrevented, true, 'The user may retry explicitly.');
    assert.equal(broken.requests.length, 2);
});

test('invalid native constraints leave the browser in charge and send nothing', () => {
    const page = fixture();
    page.form.valid = false;
    assert.equal(page.submit().defaultPrevented, false);
    assert.equal(page.requests.length, 0);
    page.idle();
});
