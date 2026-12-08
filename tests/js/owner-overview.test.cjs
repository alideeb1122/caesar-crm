const assert = require('node:assert/strict');
const { test } = require('node:test');
const { counterFrame, seriesReady, activityOptions, mountCounter, mountActivity, enterOverview } = require('../../public/js/owner-overview.js');

test('counter eases upward without overshooting and finishes exactly, including zero and large counts', () => {
    for (const target of [0, 1, 286, 9007199254740991]) {
        let previous = 0;
        for (const elapsed of [-10, 0, 16, 100, 400, 799, 800, 2000]) {
            const displayed = counterFrame(target, elapsed);
            assert.ok(Number.isSafeInteger(displayed));
            assert.ok(displayed >= previous && displayed <= target);
            previous = displayed;
        }
        assert.equal(previous, target);
    }
});

function counterEnvironment(reduced = false) {
    const attributes = new Map([['data-owner-count', '286'], ['data-owner-final', '286']]);
    const visual = { textContent: '286' };
    const element = {
        getAttribute: key => attributes.get(key) ?? null,
        hasAttribute: key => attributes.has(key),
        setAttribute: (key, content) => attributes.set(key, content),
        querySelector: () => visual,
    };
    const frames = new Map();
    const listeners = new Map();
    const motion = { matches: reduced, addEventListener: (type, fn) => listeners.set(type, fn), removeEventListener: type => listeners.delete(type) };
    let id = 0;
    let pagehide;
    const environment = {
        matchMedia: () => motion,
        requestAnimationFrame: fn => { frames.set(++id, fn); return id; },
        cancelAnimationFrame: key => frames.delete(key),
        addEventListener: (_type, fn) => { pagehide = fn; },
    };
    const step = now => { const pending = [...frames.values()]; frames.clear(); pending.forEach(fn => fn(now)); };
    return { element, visual, frames, motion, listeners, environment, step, leave: () => pagehide() };
}

test('entering counts once; unrelated mounting does not restart, and leaving restores the final value', () => {
    const fixture = counterEnvironment();
    mountCounter(fixture.element, fixture.environment);
    fixture.step(100);
    assert.equal(fixture.visual.textContent, '0');
    fixture.step(500);
    assert.equal(fixture.visual.textContent, '268');
    mountCounter(fixture.element, fixture.environment);
    assert.equal(fixture.frames.size, 1);
    fixture.leave();
    assert.equal(fixture.visual.textContent, '286');
    assert.equal(fixture.frames.size, 0);
    assert.equal(fixture.listeners.size, 0);
});

test('reduced motion keeps server-rendered final figures and schedules no animation', () => {
    const fixture = counterEnvironment(true);
    mountCounter(fixture.element, fixture.environment);
    assert.equal(fixture.visual.textContent, '286');
    assert.equal(fixture.frames.size, 0);
});

test('enabling reduced motion mid-animation immediately restores the exact figure', () => {
    const fixture = counterEnvironment();
    mountCounter(fixture.element, fixture.environment);
    fixture.step(0);
    fixture.motion.matches = true;
    fixture.listeners.get('change')({ matches: true });
    assert.equal(fixture.visual.textContent, '286');
    assert.equal(fixture.frames.size, 0);
});

const series = { current: [{ date: '2026-11-05', count: 286 }], comparison: [{ date: '2026-11-04', count: 231 }] };

test('chart refuses missing, non-integer, negative and mismatched data rather than inventing zeroes', () => {
    assert.equal(seriesReady(series), true);
    for (const malformed of [null, {}, { current: [], comparison: [] }, { ...series, comparison: [] },
        ...[-1, '286', 1.5, Infinity, Number.MAX_SAFE_INTEGER + 1].map(count => ({ ...series, current: [{ date: '2026-11-05', count }] }))]) {
        assert.equal(seriesReady(malformed), false);
    }
});

test('combined chart uses real current and comparison counts, with motion preference and date-aware tooltip', () => {
    for (const reduced of [true, false]) {
        const options = activityOptions(series, { current: 'Current', comparison: 'Previous', font: 'CaesarArabic', reduced });
        assert.deepEqual(options.series, [{ name: 'Current', type: 'column', data: [286] }, { name: 'Previous', type: 'line', data: [231] }]);
        assert.equal(options.chart.animations.enabled, !reduced);
        assert.equal(options.legend.show, true);
        assert.equal(options.tooltip.x.formatter(0, { seriesIndex: 1, dataPointIndex: 0 }), '2026-11-04');
        assert.equal(options.tooltip.x.formatter(0, { seriesIndex: 0, dataPointIndex: 0 }), '2026-11-05');
    }
});

function activityFixture({ apex = true, payload } = {}) {
    const listeners = new Map();
    const button = (module, pressed) => {
        const attributes = new Map([['data-owner-module', module], ['aria-pressed', pressed], ['data-owner-module-href', '/owner/' + module + '?lang=en']]);
        const own = { getAttribute: key => attributes.get(key) ?? null, setAttribute: (key, value) => attributes.set(key, String(value)),
            addEventListener: (type, fn) => listeners.set(module, fn), removeEventListener: () => listeners.delete(module) };
        return own;
    };
    const filters = [button('visa', 'true'), button('tickets', 'false'), button('ground', 'false')];
    const canvas = { hidden: false };
    const status = { hidden: true, textContent: '' };
    const region = {
        getAttribute: key => ({ 'data-owner-current': 'Current', 'data-owner-comparison': 'Previous', 'data-owner-chart-unavailable': 'Chart unavailable' })[key],
        querySelector: selector => ({ '[data-owner-activity]': canvas, '[data-owner-chart-status]': status, '.owner-chart-key': { hidden: false } })[selector] ?? null,
        querySelectorAll: selector => (selector === '[data-owner-module]' ? filters : []),
    };
    const drawn = [];
    const destroyed = [];
    const environment = {
        matchMedia: () => ({ matches: true, addEventListener() {}, removeEventListener() {} }),
        getComputedStyle: () => ({ fontFamily: 'CaesarArabic' }), addEventListener() {}, location: { href: 'https://crm.example.test/owner?lang=en' },
        fetch: () => { throw new Error('The chart never fetches.'); },
        ApexCharts: apex ? class { constructor(_canvas, options) { this.options = options; drawn.push(options); } render() { return Promise.resolve(); } destroy() { destroyed.push(this.options); } } : undefined,
    };
    const day = count => ({ current: [{ date: '2026-11-05', count }], comparison: [{ date: '2026-11-04', count: 0 }] });
    mountActivity(region, payload ?? { series: { visa: day(3), tickets: day(7), ground: day(0) } }, environment);
    const press = module => listeners.get(module)({ currentTarget: filters.find(filter => filter.getAttribute('data-owner-module') === module) });
    return { filters, canvas, status, drawn, destroyed, press };
}

test('service buttons redraw the chart in place from the page series and move aria-pressed with the choice', () => {
    const fixture = activityFixture();
    assert.deepEqual(fixture.drawn.map(options => options.series[0].data), [[3]], 'The pressed service draws first.');
    fixture.press('tickets');
    assert.deepEqual(fixture.drawn.map(options => options.series[0].data), [[3], [7]]);
    assert.equal(fixture.destroyed.length, 1, 'The previous chart is replaced, not stacked.');
    assert.deepEqual(fixture.filters.map(filter => filter.getAttribute('aria-pressed')), ['false', 'true', 'false']);
    fixture.press('tickets');
    assert.equal(fixture.drawn.length, 2, 'Pressing the selected service again does nothing.');
    fixture.press('ground');
    assert.deepEqual(fixture.drawn.at(-1).series[0].data, [0], 'A real zero day is drawn as zero.');
    assert.equal(fixture.status.hidden, true);
});

test('a malformed service series or a missing chart library shows the unavailable status, never an invented graph', () => {
    const broken = activityFixture({ payload: { series: { visa: { current: [{ date: '2026-11-05', count: 1 }], comparison: [] } } } });
    assert.equal(broken.drawn.length, 0);
    assert.deepEqual([broken.canvas.hidden, broken.status.hidden, broken.status.textContent], [true, false, 'Chart unavailable']);
    const offline = activityFixture({ apex: false });
    assert.deepEqual([offline.canvas.hidden, offline.status.hidden], [true, false]);
    offline.press('tickets');
    assert.deepEqual(offline.filters.map(filter => filter.getAttribute('aria-pressed')), ['false', 'true', 'false'], 'The choice still reads correctly.');
    assert.equal(offline.status.hidden, false);
});
test('loading cover lasts only for pending fonts, disappears immediately when ready, and has a failure deadline', async () => {
    for (const alreadyLoaded of [true, false]) {
        const loader = { hidden: true };
        let ready;
        let deadline;
        const document = { dispatchEvent() {}, fonts: { status: alreadyLoaded ? 'loaded' : 'loading', ready: new Promise(resolve => { ready = resolve; }) },
            querySelector: selector => selector === '[data-owner-loader]' ? loader : null };
        const environment = { setTimeout: fn => { deadline = fn; return 1; }, clearTimeout: () => {} };
        const pending = enterOverview(document, environment);
        assert.equal(loader.hidden, true, 'the cover is selected by the pre-paint class, not toggled on over already-painted content');
        ready();
        await pending;
        assert.equal(loader.hidden, true);
        if (!alreadyLoaded) assert.equal(typeof deadline, 'function');
    }
    const loader = { hidden: true };
    let deadline;
    const pending = enterOverview({ dispatchEvent() {}, fonts: { status: 'loading', ready: new Promise(() => {}) },
        querySelector: selector => selector === '[data-owner-loader]' ? loader : null },
    { setTimeout: fn => { deadline = fn; return 1; }, clearTimeout: () => {} });
    assert.equal(loader.hidden, true);
    deadline();
    await pending;
    assert.equal(loader.hidden, true);
});
