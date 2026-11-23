'use strict';

/*
 * VISA-PASSPORT-READER synthetic passports: made-up names, numbers and dates in the TD3 layout of a Syrian passport ('PN'
 * document code, SYR state). No real passport, person, photo or document text is used. Check digits are computed here
 * independently of public/js/visa-passport-reader.js, so the fixtures do not merely mirror the code under test.
 */

const VALUES = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

function digit(text) {
    let total = 0;
    [...text].forEach((char, index) => {
        total += (char === '<' ? 0 : VALUES.indexOf(char)) * [7, 3, 1][index % 3];
    });
    return String(total % 10);
}

const pad = (text, length) => (text + '<'.repeat(length)).slice(0, length);

/** Two 44-character TD3 lines; `wrongNumberDigit` breaks only the document number check digit. */
function mrz({ number, surname, given, birth, sex, expiry, wrongNumberDigit = false }) {
    const line1 = pad('PNSYR' + surname + '<<' + given.replace(/ /g, '<'), 44);
    const doc = pad(number, 9);
    const docDigit = wrongNumberDigit ? String((Number(digit(doc)) + 3) % 10) : digit(doc);
    const optional = '<'.repeat(14);
    const body = doc + docDigit + 'SYR' + birth + digit(birth) + sex + expiry + digit(expiry) + optional + digit(optional);
    const composite = digit(doc + docDigit + birth + digit(birth) + expiry + digit(expiry) + optional + digit(optional));
    return [line1, body + composite];
}

const PEOPLE = {
    first: { number: 'N01234565', surname: 'SPECIMEN', given: 'TESTA', birth: '900214', sex: 'M', expiry: '310630' },
    second: { number: 'N07654321', surname: 'SAMPLE', given: 'DEMOB', birth: '850907', sex: 'F', expiry: '290115' },
    // A machine zone whose document number is nine digits only, while the printed data page shows it with a leading N.
    numeric: { number: '004817263', printed: 'N004817263', surname: 'EXAMPLE', given: 'TESTC', birth: '920511', sex: 'F', expiry: '330228' },
};

module.exports = { digit, mrz, PEOPLE };
