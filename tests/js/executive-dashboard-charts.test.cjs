const assert = require('node:assert/strict');
const { test } = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const source = readFileSync(join(__dirname, '../../public/js/executive-dashboard.js'), 'utf8');
const labels = { current: 'Current period', comparison: 'Comparison period' };
const theme = { current: '#1b2d40', comparison: '#a98243', text: '#5e6a78', border: '#e2dfd7', font: 'CaesarArabic' };
const operations = [{ label: 'Visa requests', current: 4, comparison: 0 }, { label: 'Ordinary tickets', current: 9007199254740991, comparison: 3 }];
const attendance = [{ label: 'Regular', current: 30659, comparison: 0 }, { label: 'Overtime', current: 3599, comparison: 7200 }];

function load() {
    const window = {};
    runInNewContext(source, { window });
    return window.CaesarExecutiveDashboard;
}

class Element {
    constructor(attributes = {}) { this.attributes = { ...attributes }; this.hidden = 'hidden' in attributes; this.textContent = ''; this.children = []; this.listeners = {}; this.disabled = false; }
    getAttribute(name) { return this.attributes[name] ?? null; }
    querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; }
    querySelectorAll(selector) {
        const found = [];
        const walk = (node) => node.children.forEach((child) => { if (selector.split(', ').some((one) => child.matches(one))) found.push(child); walk(child); });
        walk(this);
        return found;
    }
    matches(selector) {
        const attribute = selector.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/);
        if (attribute) return attribute[1] in this.attributes && (attribute[2] === undefined || this.attributes[attribute[1]] === attribute[2]);
        return selector.startsWith('.') && (this.attributes.class || '').split(' ').includes(selector.slice(1));
    }
    append(...children) { this.children.push(...children); return this; }
    addEventListener(type, listener) { this.listeners[type] = listener; }
}

function page(payload, dir = 'ltr', figures = ['operations', 'attendance']) {
    const region = new Element({ 'data-executive-charts': '', hidden: '', 'data-chart-empty': 'No records in this period.', 'data-chart-unavailable': 'The chart is not shown.' });
    const data = new Element({ 'data-executive-charts-data': '' });
    data.textContent = typeof payload === 'string' ? payload : JSON.stringify(payload);
    region.append(data);
    const parts = {};
    for (const key of figures) {
        const canvas = new Element({ 'data-chart-canvas': '' });
        const status = new Element({ 'data-chart-status': '', hidden: '' });
        region.append(new Element({ 'data-executive-chart': key }).append(canvas, status));
        parts[key] = { canvas, status };
    }
    const period = new Element({ name: 'period' });
    period.value = 'week';
    const from = new Element({ name: 'from' });
    const form = new Element({ class: 'executive-dashboard-filters' }).append(period, from);
    const body = new Element().append(form, region);
    const doc = { documentElement: new Element({ dir }), querySelector: (s) => body.querySelector(s), querySelectorAll: (s) => body.querySelectorAll(s) };
    return { doc, region, parts, from, period };
}

function recorder() {
    const made = [];
    return { made, Apex: class { constructor(element, options) { this.element = element; this.options = options; made.push(this); } render() { return Promise.resolve(); } destroy() { this.destroyed = true; } } };
}

test('loads without a document and exposes only its own helpers', () => {
    const api = load();
    assert.deepEqual(Object.keys(api).sort(), ['chartOptions', 'chartState', 'hours', 'mountCharts', 'mountFilters']);
});

test('refuses unsafe, negative, fractional, non-numeric or oversized input rather than drawing a zero', () => {
    const { chartState } = load();
    assert.equal(chartState(operations), 'ready');
    for (const bad of [-1, 1.5, '4', null, undefined, NaN, Infinity, 9007199254740992]) {
        assert.equal(chartState([{ label: 'Visa requests', current: bad, comparison: 1 }]), 'unavailable', String(bad));
        assert.equal(chartState([{ label: 'Visa requests', current: 1, comparison: bad }]), 'unavailable', String(bad));
    }
    assert.equal(chartState([{ current: 1, comparison: 1 }]), 'unavailable');
    assert.equal(chartState([]), 'unavailable');
    assert.equal(chartState(null), 'unavailable');
    assert.equal(chartState(Array(4).fill({ label: 'x', current: 1, comparison: 1 })), 'unavailable');
    assert.equal(chartState([{ label: 'Regular', current: 0, comparison: 0 }, { label: 'Overtime', current: 0, comparison: 0 }]), 'empty');
});

test('grouped counts keep each module separate with no total, tooltip, toolbar or motion', () => {
    const options = load().chartOptions(operations, { labels, format: 'count', theme, rtl: false });
    assert.equal(options.chart.type, 'bar');
    assert.equal(options.chart.stacked, undefined);
    assert.deepEqual(JSON.parse(JSON.stringify(options.series)), [
        { name: 'Current period', data: [4, 9007199254740991] }, { name: 'Comparison period', data: [0, 3] }]);
    assert.deepEqual([...options.colors], ['#1b2d40', '#a98243']);
    assert.deepEqual(JSON.parse(JSON.stringify(options.xaxis.categories)), [['Visa', 'requests'], ['Ordinary', 'tickets']]);
    assert.equal(options.chart.toolbar.show, false);
    assert.equal(options.chart.zoom.enabled, false);
    assert.equal(options.chart.animations.enabled, false);
    assert.equal(options.tooltip.enabled, false);
    assert.equal(options.legend.show, false);
    assert.equal(options.dataLabels.enabled, true);
    assert.equal(options.dataLabels.formatter(9007199254740991), '9007199254740991');
    assert.equal(options.dataLabels.formatter(0), '0');
});

test('attendance bars stay in seconds and are labelled in rounded-down hours like the section', () => {
    const { chartOptions, hours } = load();
    const options = chartOptions(attendance, { labels, format: 'hours', theme, rtl: false });
    assert.deepEqual(JSON.parse(JSON.stringify(options.series)), [
        { name: 'Current period', data: [30659, 3599] }, { name: 'Comparison period', data: [0, 7200] }]);
    assert.equal(options.dataLabels.formatter(30659), '8:30');
    assert.equal(options.dataLabels.formatter(3599), '0:59');
    assert.equal(hours(7200), '2:00');
});

test('right to left mirrors categories and pairs so the first module and the current period read first', () => {
    const options = load().chartOptions(operations, { labels, format: 'count', theme, rtl: true });
    assert.deepEqual(JSON.parse(JSON.stringify(options.series)), [
        { name: 'Comparison period', data: [3, 0] }, { name: 'Current period', data: [9007199254740991, 4] }]);
    assert.deepEqual([...options.colors], ['#a98243', '#1b2d40']);
    assert.deepEqual(JSON.parse(JSON.stringify(options.xaxis.categories)), [['Ordinary', 'tickets'], ['Visa', 'requests']]);
});

test('up to 480px each period gets its own horizontal row with its end label inside the reserved value range', () => {
    const { chartOptions } = load();
    for (const rtl of [false, true]) {
        const options = chartOptions(attendance, { labels, format: 'hours', theme, rtl, compact: true });
        assert.equal(options.plotOptions.bar.horizontal, true);
        // Rows read top to bottom in both languages: first category first, current above comparison.
        assert.deepEqual(JSON.parse(JSON.stringify(options.series)), [
            { name: 'Current period', data: [30659, 3599] }, { name: 'Comparison period', data: [0, 7200] }]);
        assert.deepEqual([...options.colors], ['#1b2d40', '#a98243']);
        assert.deepEqual(JSON.parse(JSON.stringify(options.xaxis.categories)), [['Regular'], ['Overtime']]);
        assert.equal(options.xaxis.max >= 30659 * 1.6, true);
        assert.equal(options.xaxis.labels.show, false);
        assert.equal(options.yaxis.show, true);
        assert.equal(options.yaxis.opposite, rtl);
        assert.equal(options.yaxis.reversed, false);
        assert.equal(options.dataLabels.textAnchor, 'start');
        assert.equal(Math.sign(options.dataLabels.offsetX), 1);
        assert.equal(options.dataLabels.style.fontSize, '12px');
        assert.equal(options.dataLabels.formatter(3599), '0:59');
        assert.equal(options.tooltip.enabled, false);
        assert.equal(options.chart.animations.enabled, false);
    }
    const desktop = chartOptions(attendance, { labels, format: 'hours', theme, rtl: false, compact: false });
    assert.equal(desktop.plotOptions.bar.horizontal, false);
    assert.equal(desktop.yaxis.show, false);
});

test('crossing the compact width redraws the drawn chart in the other layout', () => {
    const { doc } = page({ labels, operations, attendance }, 'rtl', ['attendance']);
    const media = { matches: true, addEventListener(type, listener) { this[type] = listener; } };
    const { made, Apex } = recorder();
    load().mountCharts(doc, { matchMedia: (query) => (query === '(max-width: 480px)' ? media : null) }, Apex);
    assert.equal(made[0].options.plotOptions.bar.horizontal, true);
    media.matches = false;
    media.change();
    assert.equal(made[0].destroyed, true);
    assert.equal(made.length, 2);
    assert.equal(made[1].options.plotOptions.bar.horizontal, false);
});

test('draws only the two scoped charts and reveals them', () => {
    const { doc, region, parts } = page({ labels, operations, attendance }, 'rtl');
    const { made, Apex } = recorder();
    load().mountCharts(doc, null, Apex);
    assert.equal(region.hidden, false);
    assert.equal(made.length, 2);
    assert.equal(made[0].element, parts.operations.canvas);
    assert.equal(made[1].options.dataLabels.formatter(30659), '8:30');
    assert.equal(parts.operations.status.hidden, true);
});

test('empty, refused or failing charts show a text status and never touch the filters', async () => {
    const { doc, parts, from } = page({ labels, operations: [{ label: 'Visa requests', current: 0, comparison: 0 }], attendance: [{ label: 'Regular', current: -5, comparison: 0 }] });
    const { made, Apex } = recorder();
    const api = load();
    api.mountFilters(doc);
    api.mountCharts(doc, null, Apex);
    assert.equal(made.length, 0);
    assert.equal(parts.operations.status.textContent, 'No records in this period.');
    assert.equal(parts.attendance.status.textContent, 'The chart is not shown.');
    assert.equal(parts.attendance.canvas.hidden, true);
    assert.equal(from.disabled, true);

    const missing = page({ labels, operations, attendance });
    api.mountCharts(missing.doc, null, undefined);
    assert.equal(missing.parts.operations.status.textContent, 'The chart is not shown.');

    const thrown = page({ labels, operations, attendance });
    api.mountCharts(thrown.doc, null, class { constructor() { throw new Error('x'); } });
    assert.equal(thrown.parts.attendance.status.hidden, false);

    const rejected = page({ labels, operations, attendance });
    api.mountCharts(rejected.doc, null, class { render() { return Promise.reject(new Error('x')); } });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(rejected.parts.operations.canvas.hidden, true);
    assert.equal(rejected.parts.operations.status.textContent, 'The chart is not shown.');
});

test('a broken payload leaves the chart region hidden and the numeric sections as the reading', () => {
    const { doc, region } = page('{"operations": [', 'ltr');
    const { made, Apex } = recorder();
    assert.deepEqual([...load().mountCharts(doc, null, Apex)], []);
    assert.equal(region.hidden, true);
    assert.equal(made.length, 0);
});

test('a status written from the page is set as text, never as markup', () => {
    const { doc, region, parts } = page({ labels, operations: [{ label: '<img src=x onerror=alert(1)>', current: 0, comparison: 0 }] }, 'ltr', ['operations']);
    region.attributes['data-chart-empty'] = '<b>x</b>';
    load().mountCharts(doc, null, recorder().Apex);
    assert.equal(parts.operations.status.textContent, '<b>x</b>');
    assert.equal(parts.operations.status.innerHTML, undefined);
    assert.equal(/innerHTML|insertAdjacentHTML|eval\(|new Function/.test(source), false);
});
