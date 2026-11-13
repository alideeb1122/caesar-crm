const assert = require('node:assert/strict');
const {test} = require('node:test');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {runInNewContext} = require('node:vm');

class Status extends EventTarget {
    constructor(value) { super(); this.value = value; }
    choose(value) { this.value = value; this.dispatchEvent(new Event('change')); }
}

function open({current = 'issued', selected = current, hasStatus = true} = {}) {
    const status = hasStatus ? new Status(selected) : null;
    const inputs = [{disabled: false, value: '12.000'}, {disabled: false, value: '9.000'}];
    const fields = inputs.map((input) => ({hidden: false, querySelectorAll: () => [input]}));
    const form = {
        dataset: {currentStatus: current},
        querySelector: () => status,
        querySelectorAll: () => fields,
    };
    runInNewContext(readFileSync(join(__dirname, '../../public/js/visa-refund-fields.js'), 'utf8'), {
        document: {querySelectorAll: () => [form]},
    });
    return {status, fields, inputs};
}

test('refund amounts follow the selected status and are not submitted for other statuses', () => {
    const page = open();
    assert.deepEqual(page.fields.map((field) => field.hidden), [true, true]);
    assert.deepEqual(page.inputs.map((input) => input.disabled), [true, true]);
    page.status.choose('rejected');
    assert.deepEqual(page.fields.map((field) => field.hidden), [false, false]);
    assert.deepEqual(page.inputs.map((input) => input.disabled), [false, false]);
    page.status.choose('rejected_non_refundable');
    assert.deepEqual(page.inputs.map((input) => [input.disabled, input.value]), [[true, '12.000'], [true, '9.000']]);
});

test('an unchanged rejected status keeps selected refund fields available', () => {
    const page = open({current: 'rejected', hasStatus: false});
    assert.deepEqual(page.fields.map((field) => field.hidden), [false, false]);
    assert.deepEqual(page.inputs.map((input) => input.disabled), [false, false]);
});
