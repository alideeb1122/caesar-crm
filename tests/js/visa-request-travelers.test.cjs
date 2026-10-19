const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

class Element extends EventTarget {
    constructor() { super(); this.value = ''; this.children = []; this.attributes = {}; this.hidden = false; }
    append(...children) { for (const child of children) { child.parentElement = this; this.children.push(child); } }
    appendChild(child) { this.append(child); }
    setAttribute(name, value) { this.attributes[name] = value; }
}

function render(text) {
    const native = new Element(); native.value = text; native.required = true;
    const root = new Element(); root.hidden = true; root.dataset = {passportLabel:'Passport :number'};
    const count = new Element(); const fields = new Element(); const fallback = new Element();
    root.querySelector = selector => selector === '[data-traveler-count]' ? count : fields;
    const document = {
        querySelector: selector => selector === '[data-visa-request-travelers]' ? root : fallback,
        getElementById: () => native,
        createElement: () => new Element(),
    };
    runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-request-travelers.js'), 'utf8'), {document});
    const controls = () => fields.children.map(cell => cell.children[1]);
    const resize = number => { count.value = String(number); count.dispatchEvent(new Event('change')); };
    return {native, root, count, fields, fallback, controls, resize};
}

test('traveler count keeps passport order and reduced values in memory, posting only the visible subset through the original field', () => {
    const page = render('FIRST\r\nSECOND\r\nTHIRD\n');
    assert.equal(page.count.value, '3');
    assert.equal(page.native.value, 'FIRST\nSECOND\nTHIRD');
    assert.equal(page.native.required, false);
    assert.equal(page.fallback.hidden, true);
    const controls = page.controls();
    assert.equal(controls[2].required, true);
    page.resize(1);
    assert.equal(page.native.value, 'FIRST');
    assert.equal(controls[2].value, 'THIRD');
    assert.equal(controls[2].disabled, true);
    page.resize(3);
    assert.equal(page.native.value, 'FIRST\nSECOND\nTHIRD');
    assert.equal(controls[2].disabled, false);
    controls[1].value = 'EDITED'; controls[1].dispatchEvent(new Event('input'));
    assert.equal(page.native.value, 'FIRST\nEDITED\nTHIRD');
    page.resize(20);
    assert.equal(page.controls().filter(control => control.required).length, 20);
    assert.equal(page.controls().filter(control => !control.disabled).length, 20);
    assert(page.controls().every(control => control.name === undefined), 'No new posted fields alter the backend contract.');
});

test('blank form enhances to one required passport, but an oversized native redraw is never silently truncated', () => {
    const blank = render('');
    assert.equal(blank.count.value, '1');
    assert.equal(blank.controls()[0].required, true);
    const text = Array.from({length:21}, (_, index) => 'P' + index).join('\n');
    const oversized = render(text);
    assert.equal(oversized.native.value, text);
    assert.equal(oversized.native.required, true);
    assert.equal(oversized.fallback.hidden, false);
    assert.equal(oversized.root.hidden, true);
});
