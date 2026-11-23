const assert = require('node:assert/strict');
const {test} = require('node:test');
const reader = require('../../public/js/visa-passport-reader.js');
// Made-up passports whose check digits are computed independently of the reader under test.
const {mrz, PEOPLE} = require('../browser/visa-passport-reader/synthetic.cjs');

test('a nine-digit machine number is returned exactly as verified, never with a printed prefix added', () => {
    const [first, second] = mrz(PEOPLE.numeric);
    assert.equal(second.slice(0, 9), '004817263');
    assert.equal(reader.td3(first, second), '004817263');
    const found = new Map();
    assert.equal(reader.collect(['NOTE SPECIMEN', 'Passport No. ' + PEOPLE.numeric.printed, first, second], found), 0);
    assert.deepEqual(reader.decide(found, 0, 0), {status:'found', number:'004817263'});
    // The printed form does not fit the nine-character field, so it can never pass as the machine number.
    const printed = PEOPLE.numeric.printed + second.slice(10);
    assert.equal(reader.td3(first, printed), null);
});

test('every check digit stays strict: one changed character in line 2 refuses the pair', () => {
    const [first, second] = mrz(PEOPLE.first);
    assert.equal(reader.td3(first, second), PEOPLE.first.number);
    assert.equal(reader.td3(...mrz({...PEOPLE.first, wrongNumberDigit:true})), null);
    // An OCR slip such as S read as 5 in the issuing state, as seen on small tilted text, is refused, not corrected.
    assert.equal(reader.td3(first, second.slice(0, 10) + '5' + second.slice(11)), null);
    for (const index of [0, 5, 14, 19, 22, 27, 43]) {
        const digit = second.charAt(index) === '1' ? '2' : '1';
        assert.equal(reader.td3(first, second.slice(0, index) + digit + second.slice(index + 1)), null, 'changed index ' + index);
    }
});

test('collect records both lines of a verified pair and counts a failing pair', () => {
    const verified = new Set();
    const found = new Map();
    const bad = mrz({...PEOPLE.second, wrongNumberDigit:true});
    assert.equal(reader.collect([...mrz(PEOPLE.first), ...bad], found, verified), 1);
    assert.deepEqual([...found.values()], [PEOPLE.first.number]);
    assert.deepEqual([...verified], mrz(PEOPLE.first));
});

test('decide never suggests a number beside a competing zone or a second verified zone', () => {
    const one = new Map([['A', 'N01234565']]);
    assert.equal(reader.decide(one, 3, 0).status, 'found');
    assert.deepEqual(reader.decide(one, 1, 1), {status:'many'});
    assert.deepEqual(reader.decide(new Map([['A', 'N01234565'], ['B', 'N07654321']]), 0, 0), {status:'many'});
    assert.deepEqual(reader.decide(new Map(), 2, 1), {status:'unverified'});
    assert.deepEqual(reader.decide(new Map(), 0, 0), {status:'none'});
});

test('zone-like lines are only long runs of the machine-zone alphabet with fillers', () => {
    assert.equal(reader.zoneLike('PNSYRSAMPLE<<DEMOB<<<<'), true);
    assert.equal(reader.zoneLike('00481726355YR9205118F3302288<<<<'), true);
    assert.equal(reader.zoneLike('SPECIMENSYNTHETICTESTDOCUMENT'), false);
    assert.equal(reader.zoneLike('NO12345657SYR'), false);
    assert.equal(reader.zoneLike('PN<<SHORT<<'), false);
});

test('segments split side-by-side text at wide gaps and keep the baseline slope', () => {
    const word = (text, x0, x1) => ({text, bbox:{x0, y0:100, x1, y1:112}});
    const line = {
        text:'PNSYRSPECIMEN<<TESTA PNSYRSAMPLE<<DEMOB<< <', bbox:{x0:10, y0:100, x1:900, y1:112}, baseline:{x0:10, y0:112, x1:910, y1:103},
        words:[word('PNSYRSPECIMEN<<TESTA', 10, 300), word('PNSYRSAMPLE<<DEMOB<<', 520, 800), word('<', 806, 812)],
    };
    const parts = reader.segments(line);
    assert.deepEqual(parts.map(part => part.text), ['PNSYRSPECIMEN<<TESTA', 'PNSYRSAMPLE<<DEMOB<< <']);
    assert.deepEqual([parts[1].left, parts[1].right], [520, 812]);
    assert.ok(Math.abs(parts[0].slope + 0.01) < 1e-12);
    assert.equal(reader.segments({text:'X', bbox:{x0:1, y0:2, x1:3, y1:4}}).length, 1);
});

test('candidates merge one zone, skip a verified zone, reach the full line length, and stay bounded', () => {
    const box = (text, left, right, top, slope = 0) => ({text, left, right, top, bottom:top + 12, slope});
    const zone = [box('PNSYREXAMPLE<<TESTC<<<<<<<<<', 500, 760, 1240, -0.04), box('00481726355YR9205118F3302288<<<<', 500, 800, 1268, -0.05)];
    const [region] = reader.candidates(zone, [], 1500, 2000);
    assert.equal(region.left, (500 - 24) / 1500);
    assert.equal(region.top, (1240 - 36) / 2000);
    // Both lines read in part. A box never holds more characters than are printed, so the narrower pitch (line 1: 28
    // characters over 260 px) bounds the full 44-character reach; a line read with collapsed fillers cannot widen it.
    assert.ok(Math.abs(region.width * 1500 - (500 + 44 * 260 / 28 + 24 - 476)) < 1e-6);
    assert.ok(Math.abs(region.line * 1500 - 44 * 260 / 28) < 1e-6);
    assert.ok(Math.abs(region.angle - Math.atan(-0.045)) < 1e-9);
    assert.deepEqual(reader.candidates(zone, [box('PNSYREXAMPLE<<TESTC<<<<<<<<<<<<<<<<<<<<<<<<<', 498, 905, 1241)], 1500, 2000), []);
    const many = Array.from({length:9}, (_, index) => box('P<<' + 'A'.repeat(30), 10, 400, index * 200));
    assert.equal(reader.candidates(many, [], 1500, 2000).length, reader.SEARCH.regions);
    assert.equal(reader.candidates([box('P<<' + 'A'.repeat(30), 10, 400, 10, 2)], [], 1500, 2000)[0].angle, reader.SEARCH.tilt);
    assert.deepEqual(reader.candidates([box('SPECIMENSYNTHETICTESTDOCUMENT', 10, 400, 10)], [], 1500, 2000), []);
});

test('region scale enlarges only candidates, within the zoom and canvas bounds', () => {
    assert.equal(reader.regionScale({left:0, top:0.45, width:1, height:0.55}, 1500, 2000, 1), 1);
    assert.equal(reader.regionScale({left:0, top:0, width:1, height:1}, 3000, 4000, 1), reader.LIMITS.edge / 4000);
    assert.equal(reader.regionScale({left:0.3, top:0.6, width:0.1, height:0.02, line:0.05}, 1500, 2000, 1), reader.SEARCH.zoom);
    const wide = reader.regionScale({left:0.3, top:0.6, width:0.4, height:0.05, line:0.3}, 1500, 2000, 1);
    assert.ok(Math.abs(wide - reader.SEARCH.lineWidth / 450) < 1e-9);
    assert.ok(reader.regionScale({left:0, top:0, width:1, height:0.1, line:0.05}, 1500, 2000, 1) * 1500 <= reader.LIMITS.edge);
    // A PDF page is measured in points, not pixels: its candidates may go up to the zoom times its own slice limit.
    const pdf = reader.regionScale({left:0.35, top:0.6, width:0.33, height:0.06, line:0.31}, 595, 842, 4);
    assert.ok(Math.abs(pdf - reader.SEARCH.lineWidth / (0.31 * 595)) < 1e-9);
    assert.ok(pdf > 4);
});

class Node extends EventTarget {
    constructor(dataset = {}) { super(); this.value = ''; this.hidden = false; this.disabled = false; this.textContent = ''; this.children = []; this.attributes = {}; this.dataset = dataset; }
    appendChild(child) { this.children.push(child); }
    replaceChildren() { this.children = []; }
    setAttribute(name, value) { this.attributes[name] = value; }
    removeAttribute(name) { delete this.attributes[name]; }
    focus() {}
}

/** The real panel logic over a minimal DOM, with a fake engine whose readings finish only when the test says so. */
function panel() {
    const messages = {traveler:'T:number', reading:'reading', found:'found:number', same:'same', use:'use', replace:'replace', empty:'empty',
        duplicate:'dup', applied:'applied:number', changed:'changed', cancelled:'cancelled', many:'many', none:'none', unverified:'unverified', damaged:'damaged'};
    const parts = {};
    for (const name of ['traveler', 'file', 'status', 'result', 'number', 'current', 'note', 'apply', 'dismiss']) {
        parts[name] = new Node();
    }
    parts.result.hidden = true;
    const box = new Node({messages:JSON.stringify(messages), assets:'{}'});
    box.hidden = true;
    box.querySelector = selector => parts[selector.replace(/^\[data-passport-reader-|\]$/g, '')];
    const count = new Node();
    count.value = '2';
    const travelers = new Node();
    travelers.querySelector = () => count;
    const fields = {'request-passport-1':new Node(), 'request-passport-2':new Node()};
    const doc = {
        querySelector: selector => selector === '[data-passport-reader]' ? box : travelers,
        getElementById: id => fields[id] || null,
        createElement: () => new Node(),
    };
    const win = {setTimeout: () => 1, clearTimeout: () => {}, addEventListener: () => {}, Event};
    const pending = [];
    const engine = {read: (job, file) => new Promise(resolve => pending.push({job, file, resolve}))};
    const api = reader.init(doc, win, engine);
    const choose = name => { parts.file.files = [{name}]; parts.file.dispatchEvent(new Event('change')); };
    const settle = async (index, outcome) => { pending[index].resolve(outcome); await new Promise(resolve => setImmediate(resolve)); };
    return {api, parts, fields, pending, choose, settle, select: parts.traveler};
}

test('a late answer for a replaced file is ignored; only the current file can offer a number', async () => {
    const page = panel();
    page.choose('first');
    page.choose('second');
    assert.equal(page.pending[0].job.cancelled, 'cancelled');
    await page.settle(0, {status:'found', number:'N07654321'});
    assert.equal(page.parts.result.hidden, true);
    assert.equal(page.api.suggestion(), null);
    assert.equal(page.parts.status.textContent, 'reading');
    await page.settle(1, {status:'found', number:'004817263'});
    assert.equal(page.parts.number.textContent, '004817263');
    assert.equal(page.fields['request-passport-1'].value, '', 'reading alone never fills the field');
    page.parts.apply.dispatchEvent(new Event('click'));
    assert.equal(page.fields['request-passport-1'].value, '004817263', 'exactly the verified number, no prefix added');
});

test('changing the traveler while reading drops the answer, and typing after a preview is never overwritten', async () => {
    const page = panel();
    page.choose('first');
    page.select.value = '2';
    page.select.dispatchEvent(new Event('change'));
    assert.equal(page.parts.status.textContent, 'cancelled');
    await page.settle(0, {status:'found', number:'N01234565'});
    assert.equal(page.api.suggestion(), null);
    assert.equal(page.fields['request-passport-2'].value, '');

    page.choose('second');
    await page.settle(1, {status:'found', number:'N01234565'});
    page.fields['request-passport-2'].value = 'TYPED';
    page.parts.apply.dispatchEvent(new Event('click'));
    assert.equal(page.fields['request-passport-2'].value, 'TYPED');
    assert.equal(page.parts.status.textContent, 'changed');
});

test('ambiguous or unverified readings offer nothing and leave manual entry as it was', async () => {
    const page = panel();
    page.fields['request-passport-1'].value = 'MANUAL';
    for (const [index, status] of ['many', 'unverified', 'none'].entries()) {
        page.choose('file' + index);
        await page.settle(index, {status});
        assert.equal(page.parts.status.textContent, status);
        assert.equal(page.parts.result.hidden, true);
        assert.equal(page.fields['request-passport-1'].value, 'MANUAL');
    }
});
