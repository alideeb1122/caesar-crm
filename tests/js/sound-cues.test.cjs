const { test } = require('node:test');
const assert = require('node:assert/strict');
const { PREFERENCE, enabled, create, mountToggle } = require('../../public/js/sound-cues.js');

function memoryStorage(values = {}) {
    const data = { ...values };
    return { data, getItem: key => (Object.hasOwn(data, key) ? data[key] : null), setItem: (key, value) => { data[key] = String(value); } };
}

function audioEnvironment(result = () => Promise.resolve()) {
    const played = [];
    class Audio {
        constructor(src) { this.src = src; this.currentTime = 5; this.loaded = false; }
        play() { played.push(this.src); return result(); }
        load() { this.loaded = true; }
    }
    return { played, environment: { Audio } };
}

const sources = { announcement: '/audio/a.wav', success: '/audio/s.wav', error: '/audio/e.wav' };

test('nothing plays until the user turns sounds on, and unknown cues never play', async () => {
    const storage = memoryStorage();
    const { played, environment } = audioEnvironment();
    const cues = create(environment, { storage, account: 'staff-S1', sources });
    assert.equal(enabled(storage), false);
    assert.equal(await cues.play('success'), 'skipped');
    storage.setItem(PREFERENCE, 'on');
    assert.equal(await cues.play('notification'), 'skipped');
    assert.equal(await cues.play('error'), 'played');
    assert.deepEqual(played, ['/audio/e.wav']);
});

test('announcement plays once per new notice id, never for the baseline, a repeat poll or another tab', async () => {
    const storage = memoryStorage({ [PREFERENCE]: 'on' });
    const { played, environment } = audioEnvironment();
    const tab = create(environment, { storage, account: 'staff-S1', sources });
    assert.equal(await tab.announcement(40), 'baseline', 'Old unread rows seen first stay silent.');
    assert.equal(await tab.announcement(40), 'seen', 'A later poll or a refresh does not replay.');
    assert.equal(await tab.announcement(41), 'played');
    const otherTab = create(environment, { storage, account: 'staff-S1', sources });
    assert.equal(await otherTab.announcement(41), 'seen', 'A second tab shares the claimed id.');
    assert.equal(await tab.announcement(null), 'seen', 'Reading everything is not a new announcement.');
    assert.deepEqual(played, ['/audio/a.wav']);
});

test('an account with nothing unread still hears its first announcement; accounts do not share the marker', async () => {
    const storage = memoryStorage({ [PREFERENCE]: 'on' });
    const { played, environment } = audioEnvironment();
    const first = create(environment, { storage, account: 'staff-S1', sources });
    assert.equal(await first.announcement(null), 'baseline');
    assert.equal(await first.announcement(7), 'played');
    const second = create(environment, { storage, account: 'staff-S2', sources });
    assert.equal(await second.announcement(5), 'baseline', 'Another account on the same browser starts its own baseline.');
    for (const bad of [-1, 1.5, '9', undefined]) assert.equal(await first.announcement(bad), 'none');
    assert.deepEqual(played, ['/audio/a.wav']);
});

test('muted announcements still advance the marker, so unmuting never plays an old one', async () => {
    const storage = memoryStorage();
    const { played, environment } = audioEnvironment();
    const cues = create(environment, { storage, account: 'staff-S1', sources });
    await cues.announcement(3);
    assert.equal(await cues.announcement(4), 'skipped');
    storage.setItem(PREFERENCE, 'on');
    assert.equal(await cues.announcement(4), 'seen');
    assert.deepEqual(played, []);
});

test('a blocked or failing player is reported and changes nothing else', async () => {
    const storage = memoryStorage({ [PREFERENCE]: 'on' });
    let blocked = 0;
    const rejected = audioEnvironment(() => Promise.reject(new Error('NotAllowedError')));
    assert.equal(await create(rejected.environment, { storage, account: 'a', sources, onBlocked: () => blocked++ }).play('success'), 'blocked');
    const throwing = { Audio: class { constructor() { throw new Error('No audio'); } } };
    assert.equal(await create(throwing, { storage, account: 'a', sources, onBlocked: () => blocked++ }).play('error'), 'blocked');
    assert.equal(blocked, 2);
    const broken = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); } };
    assert.equal(await create(audioEnvironment().environment, { storage: broken, account: 'a', sources }).announcement(9), 'none');
    assert.equal(enabled(broken), false);
});

test('the toggle is revealed by script, reflects aria-pressed, persists the choice and primes players inside the click', () => {
    const storage = memoryStorage();
    const listeners = {};
    const state = { textContent: '' };
    const icon = { className: '' };
    const attributes = {};
    const button = { hidden: true, dataset: { soundOn: 'On', soundOff: 'Muted', soundUnavailable: 'No storage' },
        querySelector: selector => (selector === '[data-sound-state]' ? state : icon),
        setAttribute: (key, value) => { attributes[key] = value; }, addEventListener: (type, handler) => { listeners[type] = handler; } };
    const status = { textContent: 'old' };
    let primed = 0;
    const environment = { addEventListener: (type, handler) => { listeners['window-' + type] = handler; } };
    mountToggle(button, status, environment, storage, { prime: () => primed++ });
    assert.equal(button.hidden, false);
    assert.equal(attributes['aria-pressed'], 'false');
    assert.equal(state.textContent, 'Muted');
    listeners.click();
    assert.equal(storage.getItem(PREFERENCE), 'on');
    assert.equal(attributes['aria-pressed'], 'true');
    assert.equal(icon.className, 'ti tabler-volume');
    assert.equal(primed, 1);
    listeners.click();
    assert.equal(storage.getItem(PREFERENCE), 'off');
    assert.equal(state.textContent, 'Muted');
    assert.equal(primed, 1, 'Muting does not prepare audio.');
    storage.setItem(PREFERENCE, 'on');
    listeners['window-storage']({ key: PREFERENCE });
    assert.equal(attributes['aria-pressed'], 'true', 'A choice made in another tab is reflected.');
});

test('priming loads each configured player without playing it', () => {
    const storage = memoryStorage({ [PREFERENCE]: 'on' });
    const { played, environment } = audioEnvironment();
    const cues = create(environment, { storage, account: 'a', sources });
    cues.prime();
    assert.deepEqual(played, []);
});
