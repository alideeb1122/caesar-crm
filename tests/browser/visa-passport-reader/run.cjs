'use strict';

/*
 * VISA-PASSPORT-READER regression test: drives the real DOM entry point (public/js/visa-passport-reader.js, loaded exactly
 * as the production page loads it) in an actual Chromium-family browser, through its real file input, against the shipped
 * PDF.js/Tesseract.js assets and the synthetic fixtures in tests/Fixtures/visa-passport-reader. Nothing but this host is
 * contacted; an attempt to contact any other origin fails the run.
 *
 *   PLAYWRIGHT_CORE=<path to an installed playwright-core> [BROWSER_CHANNEL=msedge] node tests/browser/visa-passport-reader/run.cjs
 */

const { join, resolve } = require('node:path');
const assert = require('node:assert/strict');
const { start } = require('./server.cjs');
const { PEOPLE } = require('./synthetic.cjs');

const ROOT = resolve(__dirname, '../../..');
const FIXTURES = join(ROOT, 'tests/Fixtures/visa-passport-reader');

/** Expected outcome per fixture: the exact OCR/text result the reader must reach, synthetic-only and check-digit-true. */
const CASES = [
    { file: 'text-export.pdf', expect: 'found', note: 'text-layer PDF export' },
    { file: 'text-wrong-check-digit.pdf', expect: 'unverified', note: 'text PDF, broken check digit' },
    { file: 'text-two-passports.pdf', expect: 'many', note: 'ambiguous text PDF, two passports' },
    { file: 'text-competing-passports.pdf', expect: 'many', note: 'text PDF with one valid and one unverified passport zone' },
    { file: 'mixed-two-passports.pdf', expect: 'many', note: 'different passports in text and scanned PDF pages' },
    { file: 'text-four-pages.pdf', expect: 'pages', note: 'text PDF over the 3-page bound' },
    { file: 'photo-wrong-check-digit.png', expect: 'unverified', note: 'straight photo, broken check digit' },
    { file: 'photo-open-passport.png', expect: 'found', note: 'straight open-passport photo, OCR path' },
    { file: 'photo-tilted.jpg', expect: 'found', note: 'tilted, slightly blurred photo, OCR path' },
    { file: 'scan-image-only.pdf', expect: 'found', note: 'image-only (scanned) PDF, OCR fallback path' },
    { file: 'photo-distant-booklet.jpg', expect: 'found', note: 'distant booklet, small machine zone ~62% down above plain table' },
    { file: 'photo-distant-tilted-numeric.jpg', expect: 'found', number: PEOPLE.numeric.number,
        note: 'distant tilted booklet, nine-digit machine number while the printed number shows a leading N' },
    { file: 'photo-distant-wrong-check-digit.jpg', expect: 'unverified', note: 'distant booklet, broken check digit' },
    { file: 'photo-two-booklets.jpg', expect: 'many', note: 'two distant booklets in one photo, competing machine zones' },
    { file: 'scan-two-photo-pages.pdf', expect: 'found', number: PEOPLE.numeric.number,
        note: 'two-page image-only PDF, visa page then distant tilted data page' },
];

async function waitFor(page, predicate, timeoutMs) {
    const deadline = Date.now() + timeoutMs;
    for (;;) {
        const value = await page.evaluate(predicate);
        if (value) {
            return value;
        }
        if (Date.now() > deadline) {
            throw new Error('Timed out waiting for the reader to finish.');
        }
        await new Promise(r => setTimeout(r, 200));
    }
}

async function runCase(page, origin, testCase) {
    await page.goto(origin + '/_harness/harness.html', { waitUntil: 'load' });
    await page.locator('[data-passport-reader-file]').setInputFiles(join(FIXTURES, testCase.file));
    const status = await waitFor(page, () => {
        const text = document.querySelector('[data-passport-reader-status]').textContent;
        return text && text !== 'OUTCOME:reading' ? text : null;
    }, 95000);
    const resultHidden = await page.evaluate(() => document.querySelector('[data-passport-reader-result]').hidden);
    const number = resultHidden ? null : await page.evaluate(() => document.querySelector('[data-passport-reader-number]').textContent);
    const outcome = status === 'OUTCOME:found' || status === 'OUTCOME:same' ? 'found' : status.replace(/^OUTCOME:/, '');
    const field = page.locator('#request-passport-1');
    assert.equal(await field.inputValue(), '', 'reading must not fill the field');
    assert.equal(outcome, testCase.expect, `reader returned ${status}; preview: ${number ?? '(none)'}`);
    if (testCase.expect === 'found') {
        // Exactly the verified machine-zone number: never a printed variant of it, never a prefix added by convention.
        const expected = testCase.number || PEOPLE.first.number;
        assert.equal(number, expected, `synthetic preview: expected ${expected}, got ${number ?? '(none)'}`);
        await page.locator('[data-passport-reader-apply]').click();
        assert.equal(await field.inputValue(), expected, 'confirming must fill the field');
    } else {
        assert.equal(resultHidden, true, 'rejected reads must not offer a number');
    }
    return { outcome, status, number };
}

async function main() {
    const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
    const server = await start(0);
    const origin = 'http://127.0.0.1:' + server.address().port;
    const browser = await chromium.launch({ channel: process.env.BROWSER_CHANNEL || 'msedge', headless: true });
    let failures = 0;
    const offHost = new Set();
    try {
        const context = await browser.newContext({ serviceWorkers: 'block' });
        await context.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin !== origin && (url.protocol === 'http:' || url.protocol === 'https:')) {
                offHost.add(url.origin);
                return route.abort();
            }
            return route.continue();
        });
        const page = await context.newPage();
        // Only this fixture runner sees OCR output; every uploaded file here is synthetic.
        await page.addInitScript(() => {
            const NativeWorker = window.Worker;
            window.syntheticOcrAttempts = [];
            window.Worker = class extends NativeWorker {
                constructor(url, options) {
                    super(url, options);
                    if (String(url).includes('/tesseract-')) {
                        this.addEventListener('message', ({ data: reply }) => {
                            if (reply.action === 'recognize' && reply.status === 'resolve') {
                                window.syntheticOcrAttempts.push(String(reply.data.text ?? '').trim().slice(0, 320));
                            }
                        });
                    }
                }
            };
        });
        for (const testCase of CASES) {
            let outcome;
            try {
                outcome = await runCase(page, origin, testCase);
            } catch (error) {
                console.log('FAIL', testCase.file, '-', testCase.note, '- threw:', error.message);
                console.log('Synthetic OCR attempts:', JSON.stringify(await page.evaluate(() => window.syntheticOcrAttempts)));
                failures += 1;
                continue;
            }
            const pass = outcome.outcome === testCase.expect;
            console.log((pass ? 'PASS' : 'FAIL'), testCase.file, '-', testCase.note, '- expected', testCase.expect, 'got', outcome.outcome,
                outcome.number ? '(' + outcome.number + ')' : '');
            if (!pass) {
                failures += 1;
            }
        }
    } finally {
        await browser.close();
        server.close();
    }
    if (offHost.size > 0) {
        console.log('FAIL network: attempted external origins:', Array.from(offHost));
        failures += 1;
    } else {
        console.log('PASS network: every HTTP request stayed on the local test origin.');
    }
    console.log(failures === 0 ? 'All cases passed.' : failures + ' case(s) failed.');
    process.exit(failures === 0 ? 0 : 1);
}

main().catch(error => { console.error(error); process.exit(1); });
