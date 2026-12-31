const { test } = require('node:test');
const assert = require('node:assert/strict');
const { parse, withSeconds, options, locale, typedMonth, typedValue, displayMonth, inBounds } = require('../../public/js/caesar-pickers.js');

const strings = { months: ['January'], weekdays: ['Sunday'], weekdays_short: ['Sun'], year: 'Year', month: 'Month', hour: 'Hour', minute: 'Minute' };

test('native values parse as local dates and impossible values are refused', () => {
    assert.deepEqual(parse('date', '2026-12-31'), new Date(2026, 11, 31));
    assert.deepEqual(parse('datetime-local', '2026-12-31T23:05'), new Date(2026, 11, 31, 23, 5));
    assert.deepEqual(parse('datetime-local', '2026-12-31T23:05:09'), new Date(2026, 11, 31, 23, 5, 9));
    assert.deepEqual(parse('month', '2026-02'), new Date(2026, 1, 1));
    assert.deepEqual(parse('time', '08:30'), new Date(1970, 0, 1, 8, 30));
    for (const [type, value] of [['date', '2026-02-30'], ['date', '31/12/2026'], ['datetime-local', '2026-12-31 10:00'],
        ['datetime-local', '2026-12-31T24:00'], ['month', '2026-13'], ['time', '25:00'], ['time', '8:30'], ['date', '']]) {
        assert.equal(parse(type, value), null, type + ' ' + value);
    }
});

test('seconds follow the step or an existing value with seconds', () => {
    assert.equal(withSeconds('datetime-local', '1', ''), true);
    assert.equal(withSeconds('datetime-local', '60', ''), false);
    assert.equal(withSeconds('datetime-local', null, ''), false);
    assert.equal(withSeconds('time', null, '08:00:15'), true);
    assert.equal(withSeconds('date', '1', ''), false);
});

test('each type keeps its server format and shows DD/MM/YYYY with a 24-hour clock', () => {
    const date = options('date', { value: '2026-01-05', min: '2026-01-01', max: '2026-12-31', step: null }, {});
    assert.equal(date.dateFormat, 'Y-m-d');
    assert.equal(date.altFormat, 'd/m/Y');
    assert.deepEqual([date.minDate, date.maxDate, date.defaultDate], [new Date(2026, 0, 1), new Date(2026, 11, 31), new Date(2026, 0, 5)]);
    assert.equal(date.allowInput && date.altInput && date.time_24hr && date.disableMobile, true);

    const stamp = options('datetime-local', { value: '2026-01-05T09:15', min: '', max: '', step: '60' }, {});
    assert.equal(stamp.dateFormat, 'Y-m-d\\TH:i');
    assert.equal(stamp.altFormat, 'd/m/Y H:i');
    assert.equal(stamp.enableTime, true);
    assert.equal(stamp.minuteIncrement, 1);
    assert.equal(stamp.minDate, null);

    const precise = options('datetime-local', { value: '', min: '', max: '', step: '1' }, {});
    assert.equal(precise.dateFormat, 'Y-m-d\\TH:i:S');
    assert.equal(precise.enableSeconds, true);

    const clock = options('time', { value: '18:00', min: '08:00', max: '20:00', step: '900' }, {});
    assert.deepEqual([clock.dateFormat, clock.altFormat, clock.noCalendar, clock.minTime, clock.maxTime, clock.minuteIncrement], ['H:i', 'H:i', true, '08:00', '20:00', 15]);
    assert.equal('minDate' in clock, false);
});

test('the locale starts the week on Saturday with the page strings', () => {
    const result = locale(strings);
    assert.equal(result.firstDayOfWeek, 6);
    assert.deepEqual(result.months.longhand, ['January']);
    assert.deepEqual(result.weekdays.shorthand, ['Sun']);
    assert.equal(result.ordinal(), '');
});

test('typed months accept MM/YYYY and the native form, and bounds compare months', () => {
    assert.equal(typedMonth('3/2026'), '2026-03');
    assert.equal(typedMonth(' 12 / 2026 '), '2026-12');
    assert.equal(typedMonth('2026-7'), '2026-07');
    assert.equal(typedMonth('13/2026'), null);
    assert.equal(typedMonth('March'), null);
    assert.equal(displayMonth('2026-03'), '03/2026');
    assert.equal(displayMonth(''), '');
    assert.equal(inBounds('2026-03', '2026-01', '2026-12'), true);
    assert.equal(inBounds('2027-01', '', '2026-12'), false);
    assert.equal(inBounds('2025-12', '2026-01', ''), false);
});

test('manual entry rejects rollover and keeps local flight and attendance times', () => {
    assert.equal(typedValue('date', '31/02/2026'), null);
    assert.equal(typedValue('date', '29/02/2028'), '2028-02-29');
    assert.equal(typedValue('datetime-local', '1/2/2027 9:05'), '2027-02-01T09:05');
    assert.equal(typedValue('datetime-local', '1/2/2027'), null);
    assert.equal(typedValue('datetime-local', '31/12/2026 23:59:07', true), '2026-12-31T23:59:07');
    assert.equal(typedValue('time', '24:05'), null);
    assert.equal(typedValue('month', '13/2026'), null);
    assert.equal(typedValue('date', ''), '');
});
