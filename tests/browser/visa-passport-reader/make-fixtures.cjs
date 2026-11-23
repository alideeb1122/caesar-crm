'use strict';

/*
 * VISA-PASSPORT-READER: regenerates the synthetic fixtures in tests/Fixtures/visa-passport-reader with a local Chromium-family
 * browser. Pass a scratch output directory to regenerate fixtures without replacing the checked-in snapshots.
 *
 *   PLAYWRIGHT_CORE=<path to an installed playwright-core> [BROWSER_CHANNEL=msedge] node tests/browser/visa-passport-reader/make-fixtures.cjs
 */

const { mkdirSync, writeFileSync, readFileSync } = require('node:fs');
const { join, resolve } = require('node:path');
const { mrz, PEOPLE } = require('./synthetic.cjs');

const ROOT = resolve(__dirname, '../../..');
const OUT = process.argv[2] ? resolve(process.argv[2]) : join(ROOT, 'tests/Fixtures/visa-passport-reader');
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const FONT = 'data:font/ttf;base64,' + readFileSync(join(ROOT, 'public/ui/vuexy/brand/IBMPlexSansArabic-Regular.ttf')).toString('base64');

const escape = text => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** A made-up data page: labels, a placeholder portrait and the machine zone at its foot. */
function dataPage(person, options = {}) {
    const lines = mrz(person);
    return `<section class="data">
        <div class="portrait"><svg viewBox="0 0 100 120" width="100%" height="100%"><rect width="100" height="120" fill="#cfd8dc"/>
            <circle cx="50" cy="45" r="22" fill="#90a4ae"/><ellipse cx="50" cy="118" rx="40" ry="36" fill="#90a4ae"/></svg></div>
        <dl class="fields">
            <dt>Type / النوع</dt><dd>P</dd><dt>Code / الرمز</dt><dd>SYR</dd>
            <dt>Passport No. / رقم الجواز</dt><dd>${options.labelNumber || person.number}</dd>
            <dt>Surname / الكنية</dt><dd>${person.surname}</dd><dt>Given names / الاسم</dt><dd>${person.given}</dd>
            <dt>Date of birth</dt><dd>${person.birth}</dd><dt>Date of expiry</dt><dd>${person.expiry}</dd>
            <dt>Note</dt><dd>SPECIMEN — SYNTHETIC TEST DOCUMENT</dd>
        </dl>
        <div class="mrz">${lines.map(line => `<div>${escape(line)}</div>`).join('')}</div>
    </section>`;
}

const PHOTO_CSS = `
    body { margin: 0; background: #6d5a4b; }
    .book { width: 1200px; height: 1700px; position: relative; background: #f4efe3; overflow: hidden; }
    .visa { height: 820px; padding: 60px; box-sizing: border-box; background:
        repeating-linear-gradient(35deg, #efe6d2 0 14px, #f6f0e2 14px 28px); color: #8d7b5d; font: 28px serif; }
    .visa h2 { font-size: 44px; margin: 0 0 30px; letter-spacing: 4px; }
    .fold { height: 10px; background: linear-gradient(#cbbd9f, #fff 40%, #cbbd9f); }
    .data { height: 870px; padding: 50px 60px; box-sizing: border-box; position: relative;
        background: repeating-radial-gradient(circle at 30% 40%, #e6f0e8 0 6px, #f2f7f1 6px 12px); }
    .portrait { position: absolute; left: 60px; top: 70px; width: 300px; height: 380px; }
    .fields { position: absolute; left: 400px; top: 60px; margin: 0; font: 26px sans-serif; color: #263238;
        display: grid; grid-template-columns: 330px 1fr; row-gap: 10px; }
    .fields dd { margin: 0; font-weight: 600; }
    /* ICAO 9303 requires the machine-readable lines to sit on a plain, unpatterned "quiet zone"; this is not a background
       for the rest of the data page's security pattern, so the fixture does not give it one either. */
    .mrz { position: absolute; left: 50px; right: 40px; bottom: 60px; padding: 6px 10px; background: #fff;
        font: 40px 'Lucida Console', monospace; color: #111; letter-spacing: 1.5px; line-height: 1.6; white-space: pre; }`;

function photoHtml(person, tilt = 0) {
    return `<!doctype html><meta charset="utf-8"><style>${PHOTO_CSS}
        .stage { width: 1300px; height: 1800px; display: flex; align-items: center; justify-content: center; background: #6d5a4b; }
        .book { transform: rotate(${tilt}deg) scale(${tilt ? 0.96 : 1}); filter: ${tilt ? 'blur(0.3px) brightness(0.98)' : 'none'}; }</style>
        <div class="stage"><div class="book">
            <div class="visa"><h2>VISAS · تأشيرات</h2><p>SPECIMEN PAGE — NOT A REAL DOCUMENT</p><p>صفحة اختبار اصطناعية</p></div>
            <div class="fold"></div>${dataPage(person)}
        </div></div>`;
}

/**
 * A phone photo taken from further away: one or more open booklets small in a portrait frame, their machine zones only
 * about 62% of the way down because the lower part of the photo is plain table, slightly tilted, at a messaging-app size.
 */
function distantHtml(people, { tilt = 0, visaOnly = false } = {}) {
    const books = people.map(({ person, labelNumber }) => `<div class="book">
            <div class="visa"><h2>VISAS · تأشيرات</h2><p>SPECIMEN PAGE — NOT A REAL DOCUMENT</p><p>صفحة اختبار اصطناعية</p></div>
            ${visaOnly ? '' : `<div class="fold"></div>${dataPage(person, { labelNumber })}`}
        </div>`).join('');
    return `<!doctype html><meta charset="utf-8"><style>${PHOTO_CSS}
        body { background: #7b6853; }
        .stage { width: 1500px; height: 2000px; position: relative; overflow: hidden;
            background: radial-gradient(ellipse at 50% 30%, #8a7660, #6f5d49 70%); }
        .row { position: absolute; left: 0; right: 0; top: 600px; display: flex; justify-content: center; gap: 40px;
            transform: rotate(${tilt}deg); transform-origin: 50% 40%; }
        .book { flex: none; zoom: ${people.length > 1 ? 0.34 : 0.42}; box-shadow: 0 30px 60px rgba(0,0,0,.35); }</style>
        <div class="stage"><div class="row">${books}</div></div>`;
}

/** A4 PDF pages whose machine zone is real PDF text in an embedded OFL font (as a browser's "Save as PDF" export makes). */
function textPdfHtml(pages) {
    return `<!doctype html><meta charset="utf-8"><style>
        @font-face { font-family: Plex; src: url('${FONT}'); }
        @page { size: A4; margin: 0; }
        body { margin: 0; font-family: Plex, sans-serif; }
        .page { width: 210mm; height: 297mm; position: relative; page-break-after: always; overflow: hidden; }
        .page:last-child { page-break-after: auto; }
        .page h1 { font-size: 16pt; margin: 18mm 15mm 6mm; }
        .data { position: relative; margin: 0 15mm 12mm; height: 105mm; border: 0.3mm solid #90a4ae; background: #f2f7f1; }
        .portrait { position: absolute; left: 6mm; top: 6mm; width: 32mm; height: 40mm; }
        .fields { position: absolute; left: 45mm; top: 4mm; margin: 0; font-size: 9pt; display: grid; grid-template-columns: 40mm 1fr; }
        .fields dd { margin: 0; }
        .mrz { position: absolute; left: 5mm; right: 5mm; bottom: 6mm; font-size: 11.5pt; letter-spacing: 0.4pt; white-space: pre; }</style>
        ${pages.map(page => `<div class="page"><h1>Synthetic passport export — test only</h1>${page}</div>`).join('')}`;
}

async function main() {
    mkdirSync(OUT, { recursive: true });
    const channel = process.env.BROWSER_CHANNEL || 'msedge';
    const browser = await chromium.launch({ channel, headless: true });
    try {
        const page = await browser.newPage({ viewport: { width: 1300, height: 1800 }, deviceScaleFactor: 1 });
        // Offline only: the pages are in memory and the font and scan are data URLs; any other request is refused.
        await page.route('**/*', route => route.request().url().startsWith('data:') ? route.continue() : route.abort());

        await page.setContent(photoHtml(PEOPLE.first));
        const straight = await page.locator('.stage').screenshot({ type: 'png' });
        writeFileSync(join(OUT, 'photo-open-passport.png'), straight);
        await page.setContent(photoHtml(PEOPLE.first, 2));
        const tilted = await page.locator('.stage').screenshot({ type: 'jpeg', quality: 80 });
        writeFileSync(join(OUT, 'photo-tilted.jpg'), tilted);
        await page.setContent(photoHtml({ ...PEOPLE.first, wrongNumberDigit: true }));
        writeFileSync(join(OUT, 'photo-wrong-check-digit.png'), await page.locator('.stage').screenshot({ type: 'png' }));

        const pdf = async (html, name) => {
            await page.setContent(html, { waitUntil: 'load' });
            await page.evaluate(() => document.fonts.ready);
            writeFileSync(join(OUT, name), await page.pdf({ preferCSSPageSize: true, printBackground: true }));
        };
        await pdf(textPdfHtml([dataPage(PEOPLE.first)]), 'text-export.pdf');
        await pdf(textPdfHtml([dataPage({ ...PEOPLE.first, wrongNumberDigit: true })]), 'text-wrong-check-digit.pdf');
        await pdf(textPdfHtml([dataPage(PEOPLE.first) + dataPage(PEOPLE.second)]), 'text-two-passports.pdf');
        await pdf(textPdfHtml([dataPage(PEOPLE.first) + dataPage({ ...PEOPLE.second, wrongNumberDigit: true })]), 'text-competing-passports.pdf');
        await pdf(textPdfHtml([1, 2, 3, 4].map(() => '<p>Blank synthetic page</p>')), 'text-four-pages.pdf');

        // A flatbed scan: the same straight page as one PNG covering the sheet and no text object at all (unlike a
        // handheld photo, a scan is not tilted or blurred).
        const scan = `data:image/png;base64,${straight.toString('base64')}`;
        await pdf(`<!doctype html><style>@page { size: A4; margin: 0; } body { margin: 0; } img { width: 210mm; height: 297mm; object-fit: contain; display: block; }</style><img src="${scan}">`, 'scan-image-only.pdf');
        await pdf(`<!doctype html><style>@page { size: A4; margin: 0; } body { margin: 0; } .scan { break-before: page; width: 210mm; height: 297mm; object-fit: contain; display: block; }</style>${textPdfHtml([dataPage(PEOPLE.second)])}<img class="scan" src="${scan}">`, 'mixed-two-passports.pdf');

        await page.setViewportSize({ width: 1500, height: 2000 });
        const distant = async (people, options, name) => {
            await page.setContent(distantHtml(people, options));
            const shot = await page.locator('.stage').screenshot({ type: 'jpeg', quality: 80 });
            if (name) {
                writeFileSync(join(OUT, name), shot);
            }
            return shot;
        };
        await distant([{ person: PEOPLE.first }], {}, 'photo-distant-booklet.jpg');
        const far = await distant([{ person: PEOPLE.numeric, labelNumber: PEOPLE.numeric.printed }], { tilt: -2.5 }, 'photo-distant-tilted-numeric.jpg');
        await distant([{ person: { ...PEOPLE.first, wrongNumberDigit: true } }], {}, 'photo-distant-wrong-check-digit.jpg');
        await distant([{ person: PEOPLE.first }, { person: PEOPLE.second }], {}, 'photo-two-booklets.jpg');
        // Two photographed pages saved as one image-only PDF: a visa page first, the distant tilted data page second.
        const visaPage = await distant([{ person: PEOPLE.first }], { visaOnly: true });
        const sheet = shot => `<img class="scan" src="data:image/jpeg;base64,${shot.toString('base64')}">`;
        await pdf(`<!doctype html><style>@page { size: A4; margin: 0; } body { margin: 0; } .scan { break-after: page; width: 210mm; height: 297mm; object-fit: contain; display: block; } .scan:last-child { break-after: auto; }</style>${sheet(visaPage)}${sheet(far)}`, 'scan-two-photo-pages.pdf');
    } finally {
        await browser.close();
    }
}

main().catch(error => { console.error(error); process.exit(1); });
