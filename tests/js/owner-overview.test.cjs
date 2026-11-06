const assert = require('node:assert/strict');
const { test } = require('node:test');
const { counterFrame, seriesReady, activityOptions, queueReady, donutOptions, hoursShare, chartThousandths, mountCounter, enterOverview } = require('../../public/js/owner-overview.js');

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

test('ring totals only supplied queue stages and refuses unsafe totals', () => {
    const rows = [{ label: 'New', value: 4 }, { label: 'Awaiting head', value: 3 }];
    assert.equal(queueReady(rows), true);
    assert.equal(queueReady([{ label: 'Bad', value: Number.MAX_SAFE_INTEGER }, { label: 'Overflow', value: 1 }]), false);
    const options = donutOptions(rows, { font: 'CaesarArabic', reduced: true, totalLabel: 'Visa queue' });
    assert.deepEqual(options.series, [4, 3]);
    assert.equal(options.plotOptions.pie.donut.labels.total.formatter(), '7');
    assert.equal(options.chart.animations.enabled, false);
});

test('approved hours share never invents an attendance rate or a denominator for no time', () => {
    for (const [regular, overtime, expected] of [[28800, 7200, 80], [1, 2, 33.3], [0, 1, 0], [1, 0, 100], [0, 0, null], [-1, 1, null], [null, 1, null]]) {
        assert.equal(hoursShare(regular, overtime), expected);
    }
});

test('money chart uses exact integer thousandths, including losses, and refuses unsafe amounts instead of rounding', () => {
    for (const [amount, expected] of [['123.456', 123456], ['-49.500', -49500], ['0.000', 0],
        ['9007199254740.991', Number.MAX_SAFE_INTEGER], ['9007199254740.992', null], ['999999999999999.998', null], ['1.23', null], [1.234, null]]) {
        assert.equal(chartThousandths(amount), expected);
    }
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
