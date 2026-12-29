// load.js — offline spreadsheet loader: File -> {snapshot, checks, issues, pivots, macro}.
// XLSX/XLSM via ExcelJS, CSV/TSV via local parser, XLS/XLSB/ODS via SheetJS (best-effort). Nothing is executed or fetched.
import {inspectPivots} from './pivots.js'
import {macros} from './vba.mjs'
import Excel from 'exceljs';
import Zip from 'jszip';
import { convert } from '../importer.js';
import { references } from './reference.js';

const MB = 1024 * 1024;
const L = { bytes: 10 * MB, entries: 2000, unzipped: 120 * MB, entry: 60 * MB, ratio: 200, sheets: 64, rows: 100000, cols: 2000, cells: 500000, merges: 20000, text: 32767 };

class LoadError extends Error { name = 'LoadError'; }
const fail = msg => { throw new LoadError(msg); };
const E = {
  unsupported: 'نوع الملف غير مدعوم. الأنواع المدعومة: XLSX وXLSM وCSV وTSV وXLS وXLSB وODS',
  big: 'حجم الملف يتجاوز 10 ميغابايت',
  broken: 'الملف تالف أو غير مكتمل ولا يمكن قراءته',
  encrypted: 'الملف محمي بكلمة مرور أو مشفّر. احفظه دون حماية ثم أعد المحاولة',
  external: 'الملف يحوي ارتباطات بمصنفات أو مصادر بيانات خارجية، وهي غير مدعومة',
  active: 'الملف يحوي محتوى نشطاً غير آمن (ActiveX أو كائنات OLE أو ماكرو Excel 4 أو دوال اتصال)، ولا يمكن فتحه',
  lib: 'مكتبة قراءة الصيغ القديمة غير متوفرة',
  empty: 'الملف لا يحوي أوراق بيانات',
  limit: what => `الملف يتجاوز حدود التجربة (${what}). صغّره أو قسّمه ثم أعد المحاولة`,
};
const W = {
  macro: 'الملف يحوي ماكرو؛ لم يُشغَّل ولم يُحتفظ به',
  pivots: n => `${n} جدول محوري • راجع خيارات التحديث في الربط والتوافق`,
  legacy: 'استيراد تقريبي من صيغة غير XLSX: القيم والصيغ فقط، وقد تختلف التنسيقات وبعض النتائج',
  names: 'الأسماء المعرّفة لم تُستورد وقد تفشل الصيغ التي تستخدمها',
  inert: n => `${n} خلية تبدأ بعلامة صيغة (= + - @) بقيت نصاً ولم تُنفَّذ`,
  encoding: 'الترميز ليس UTF-8، فقُرئ الملف بترميز Windows-1256',
  quote: 'علامة اقتباس غير مغلقة؛ قُرئ ما بعدها كنص واحد',
  long: 'نصوص أطول من 32767 حرفاً قُصّت',
  rename: 'أسماء أوراق غير صالحة أعيدت تسميتها',
  merge: 'بعض الخلايا المدمجة المتداخلة لم تُدمج',
  array: 'صيغ صفيف استوردت كصيغ عادية',
};
const PART_WARN = [
  [/^xl\/charts\//i, 'الرسوم البيانية لم تُستورد'],
  [/^xl\/chartsheets\//i, 'أوراق الرسوم البيانية لم تُستورد'],
  [/^xl\/media\//i, 'الصور والأشكال لم تُستورد'],
  [/^xl\/(comments\d*\.(xml|bin)|threadedComments\/)/i, 'التعليقات لم تُستورد'],
  [/^xl\/tables\//i, 'الجداول المنسّقة استوردت كنطاقات عادية'],
  [/^xl\/(slicers|slicerCaches|timelines|timelineCaches)\//i, 'مقسّمات البيانات والمخططات الزمنية لم تُستورد'],
  [/^xl\/ctrlProps\//i, 'عناصر التحكم في النماذج لم تُستورد'],
  [/^xl\/embeddings\//i, 'الكائنات المضمّنة لم تُستورد'],
];
const SHEET_WARN = [
  [/<(?:\w+:)?dataValidation[\s>]/, 'قواعد التحقق من صحة البيانات لم تُستورد'],
  [/<(?:\w+:)?conditionalFormatting[\s>]/, 'التنسيق الشرطي لم يُستورد'],
  [/<(?:\w+:)?sparklineGroup[\s>]/, 'خطوط المؤشرات (Sparklines) لم تُستورد'],
  [/<autoFilter[\s>\/]/, 'عوامل التصفية التلقائية لم تُستورد'],
  [/<sheetProtection[\s>\/]/, 'حماية الأوراق لم تُطبَّق'],
  [/<f\b[^>]*\bt="dataTable"/, 'جداول "ماذا لو" قد لا تُحسب'],
];
// convert() issue texts -> Arabic. 'external link' is rejected instead.
const CONV = [
  [/^duplicate sheet name/, 'أسماء أوراق مكررة أعيدت تسميتها'],
  [/^hyperlink/, 'روابط تشعبية لم تُستورد أهدافها'],
  [/^shared formula/, 'صيغ مشتركة ناقصة لم تُستورد'],
  [/^formula text missing/, 'صيغ بلا نص لم تُستورد'],
  [/^GETPIVOTDATA/, 'صيغ GETPIVOTDATA تعتمد على جداول محورية ثابتة'],
  [/^array formula/, W.array],
];
const EXT_REF = /\[[^\[\]]+\][^\[\]!(),]*!|(?:file|https?|ftp):/i;
const UNSAFE_FN = /(?:^|[^\w.])(?:RTD|WEBSERVICE|CALL|REGISTER(?:\.ID)?|EXEC|IMAGE|STOCKHISTORY)\s*\(/i;
const SHEETJS_ERR = { 0: '#NULL!', 7: '#DIV/0!', 15: '#VALUE!', 23: '#REF!', 29: '#NAME?', 36: '#NUM!', 42: '#N/A', 43: '#GETTING_DATA' };
const NUM = /^-?(0|[1-9]\d*)(?:\.(\d+))?$/;

const clean = s => String(s ?? '').replace(/[\u0000-\u001f\u007f]/g, '').slice(0, 31);
const sheetName = (s, i) => clean(String(s ?? '').replace(/[\[\]:*?\/\\]/g, ' ')).replace(/^'+|'+$/g, '').trim() || `Sheet${i + 1}`;
const colNum = a => [...a].reduce((n, ch) => n * 26 + ch.charCodeAt(0) - 64, 0);
const count = (s, re) => { let n = 0; re.lastIndex = 0; while (re.exec(s)) n++; return n; };
function hasU16(u8, s) {
  const p = new Uint8Array(s.length * 2);
  for (let i = 0; i < s.length; i++) p[i * 2] = s.charCodeAt(i);
  outer: for (let i = 0; i <= u8.length - p.length; i++) {
    if (u8[i] !== p[0]) continue;
    for (let j = 1; j < p.length; j++) if (u8[i + j] !== p[j]) continue outer;
    return true;
  }
  return false;
}

export async function load(file) {
  try {
    if (!file || typeof file.arrayBuffer !== 'function') fail(E.unsupported);
    const ext = /\.([a-z0-9]+)$/i.exec(file.name || '')?.[1].toLowerCase();
    if (!['xlsx', 'xlsm', 'csv', 'tsv', 'xls', 'xlsb', 'ods'].includes(ext)) fail(E.unsupported);
    if (file.size > L.bytes) fail(E.big);
    if (!file.size) fail(E.broken);
    const ab = await file.arrayBuffer(), u8 = new Uint8Array(ab);
    if (u8.length > L.bytes) fail(E.big);
    const isZip = u8[0] === 0x50 && u8[1] === 0x4b && u8[2] === 3 && u8[3] === 4;
    const isCfb = [0xd0, 0xcf, 0x11, 0xe0, 0xa1, 0xb1, 0x1a, 0xe1].every((b, i) => u8[i] === b);
    if (ext === 'csv' || ext === 'tsv') {
      if (isZip || isCfb) fail(E.unsupported);
      return text(u8, ext, file.name);
    }
    if (isCfb) {
      if (hasU16(u8, 'EncryptedPackage')) fail(E.encrypted);
      return await legacy(u8, { issues: [], pivots: 0, macro: hasU16(u8, '_VBA_PROJECT') });
    }
    if (!isZip) fail(E.unsupported);
    const names = scanZip(u8), ctx = { issues: [], pivots: 0, macro: false };
    if (names.includes('xl/workbook.xml')) return await ooxml(ab, names, ctx);
    if (names.includes('xl/workbook.bin')) { parts(names, ctx); return await legacy(u8, ctx); }
    if (names.includes('mimetype') && names.includes('content.xml')) { await ods(u8, names, ctx); return await legacy(u8, ctx); }
    fail(E.unsupported);
  } catch (e) {
    throw e instanceof LoadError ? e : new LoadError(E.broken, { cause: e });
  }
}

// Read the ZIP central directory without inflating anything: sizes, encryption, bomb ratios.
function scanZip(u8) {
  const dv = new DataView(u8.buffer, u8.byteOffset, u8.byteLength);
  let e = -1;
  for (let i = u8.length - 22; i >= Math.max(0, u8.length - 65557); i--) if (dv.getUint32(i, true) === 0x06054b50) { e = i; break; }
  if (e < 0) fail(E.broken);
  const n = dv.getUint16(e + 10, true);
  let p = dv.getUint32(e + 16, true), total = 0;
  if (n === 0xffff || p === 0xffffffff) fail(E.limit('حجم الملف المضغوط'));
  if (n > L.entries) fail(E.limit('عدد عناصر الملف المضغوط'));
  const names = new Set(), dec = new TextDecoder();
  for (let k = 0; k < n; k++) {
    if (p + 46 > e || dv.getUint32(p, true) !== 0x02014b50) fail(E.broken);
    const flags = dv.getUint16(p + 8, true), cs = dv.getUint32(p + 20, true), us = dv.getUint32(p + 24, true);
    const nl = dv.getUint16(p + 28, true), name = dec.decode(u8.subarray(p + 46, p + 46 + nl));
    if (flags & 1) fail(E.encrypted);
    if (us === 0xffffffff || cs === 0xffffffff || us > L.entry || (total += us) > L.unzipped) fail(E.limit('حجم الملف بعد فك الضغط'));
    if (us > MB && us > cs * L.ratio) fail(E.limit('نسبة الضغط'));
    if (names.has(name)) fail(E.broken);
    names.add(name);
    p += 46 + nl + dv.getUint16(p + 30, true) + dv.getUint16(p + 32, true);
  }
  return [...names];
}

// Package-level rules shared by XLSX/XLSM/XLSB.
function parts(names, ctx) {
  const any = re => names.some(n => re.test(n));
  if (any(/^xl\/(externalLinks\/|connections\.(xml|bin)$|queryTables\/)/i)) fail(E.external);
  if (any(/^xl\/(activeX|macrosheets|dialogsheets)\/|^xl\/embeddings\/.*\.bin$/i)) fail(E.active);
  ctx.macro = any(/(^|\/)vbaProject\.bin$/i);
  ctx.pivots = names.filter(n => /^xl\/pivotTables\/pivotTable\d+\.(xml|bin)$/i.test(n)).length;
  for (const [re, msg] of PART_WARN) if (any(re)) ctx.issues.push(msg);
}

async function ooxml(ab, names, ctx) {
  parts(names, ctx);
  const zip = await Zip.loadAsync(ab).catch(() => fail(E.broken));
  const read = async n => (await zip.file(n)?.async('string')) ?? fail(E.broken);

  let detached=false;
  for (const n of names.filter(n => /^xl\/(.+\/)?_rels\/[^/]+\.rels$/i.test(n))) {
    const xml=await read(n);
    const safe=xml.replace(/<Relationship\b[^>]*>/g, r=>{
      if(!/TargetMode\s*=\s*["']External["']/i.test(r))return r;
      if(/^xl\/pivotCache\/_rels\/pivotCacheDefinition\d+\.xml\.rels$/i.test(n) && /Type\s*=\s*["'][^"']*\/externalLinkPath["']/i.test(r)){
        ctx.issues.push('مصدر الجدول المحوري خارجي. عُرضت البيانات المحفوظة فقط دون الاتصال بالمصدر أو تحديثه.');
        return '';
      }
      if(!/Type\s*=\s*["'][^"']*\/(hyperlink|image)["']/i.test(r))fail(E.external);
      return r;
    });
    if(safe!==xml){zip.file(n,safe);detached=true;}
  }
  let userNames = 0;
  for (const m of (await read('xl/workbook.xml')).matchAll(/<definedName\b([^>]*)>([^<]*)</g)) {
    if (EXT_REF.test(m[2])) fail(E.external);
    if (!/name="_xlnm\./.test(m[1])) userNames++;
  }
  if (userNames) ctx.issues.push(W.names);

  const sheets = names.filter(n => /^xl\/worksheets\/[^/]+\.xml$/i.test(n));
  if (sheets.length > L.sheets) fail(E.limit('عدد الأوراق'));
  let mergeArea=0, cells = 0, merges = 0;
  for (const n of sheets) {
    const x = await read(n);
    if ((cells += count(x, /<c[\s>\/]/g)) > L.cells) fail(E.limit('عدد الخلايا'));
    let maxR = 0, maxC = 0;
    for (const m of x.matchAll(/<row\s[^>]*?\br="(\d+)"/g)) maxR = Math.max(maxR, +m[1]);
    for (const m of x.matchAll(/<c\s[^>]*?\br="([A-Z]{1,3})\d+"/g)) maxC = Math.max(maxC, colNum(m[1]));
    for (const m of x.matchAll(/<mergeCell\s[^>]*?\bref="[A-Z]+\d+:([A-Z]{1,3})(\d+)"/g)) {
      const start=/ref="([A-Z]+)(\d+)/.exec(m[0]);
      mergeArea+=(+m[2]-Number(start[2])+1)*(colNum(m[1])-colNum(start[1])+1);
      if(mergeArea>L.cells)fail(E.limit('مساحة الدمج'));
      merges++; maxR = Math.max(maxR, +m[2]); maxC = Math.max(maxC, colNum(m[1]));
    }
    if (merges > L.merges) fail(E.limit('عدد الخلايا المدمجة'));
    if (maxR > L.rows) fail(E.limit('عدد الصفوف'));
    if (maxC > L.cols) fail(E.limit('عدد الأعمدة'));
    for (const [re, msg] of SHEET_WARN) if (re.test(x)) ctx.issues.push(msg);
  }

  // VBA and ribbon callbacks are dropped before ExcelJS sees the package.
  const strip = names.filter(n => /^xl\/(vbaProject\.bin|vbaProjectSignature\w*\.bin|vbaData\.xml)$|^customUI\//i.test(n));
  let plans=[],procs=[]
  if(ctx.pivots)try{plans=await inspectPivots(zip)}catch{ctx.issues.push('تعذّر تحليل تعريف الجدول المحوري')}
  if(ctx.macro)try{
    const code=zip.file('xl/vbaProject.bin')
    if(!code||code._data.uncompressedSize>4000000)throw Error()
    procs=macros(await code.async('uint8array'))
  }catch{ctx.issues.push('تعذّر فحص وحدات الماكرو، بقيت معطلة')}
  strip.forEach(n => zip.remove(n));
  const buf = detached || strip.length ? await zip.generateAsync({ type: 'arraybuffer', compression: 'STORE' }) : ab;

  const book = new Excel.Workbook();
  await book.xlsx.load(buf).catch(() => fail(E.broken));
  if (!book.worksheets.length) fail(E.empty);
  const { snapshot, checks, issues } = convert(book);
  await references(zip, { getWorksheet: n => book.getWorksheet(n) || { id: NaN } }, checks); // chartsheets have no ExcelJS sheet
  return {...finish(snapshot, checks, issues, ctx),plans,procs};
}

async function ods(u8, names, ctx) {
  const zip = await Zip.loadAsync(u8).catch(() => fail(E.broken));
  const read = async n => (await zip.file(n)?.async('string')) ?? '';
  if (!(await read('mimetype')).trim().startsWith('application/vnd.oasis.opendocument.spreadsheet')) fail(E.unsupported);
  if (/encryption-data/.test(await read('META-INF/manifest.xml'))) fail(E.encrypted);
  const x = await read('content.xml');
  if (!x) fail(E.broken);
  if (/<(table:table-source|office:dde-source|table:dde-link)[\s>\/]/.test(x)) fail(E.external);
  ctx.macro = names.some(n => /^(Basic|Scripts)\//.test(n)) || /<(office:event-listeners|office:script)[\s>\/]/.test(x);
  ctx.pivots = count(x, /<table:data-pilot-table[\s>]/g);
  if (/<table:content-validation[\s>]/.test(x)) ctx.issues.push(SHEET_WARN[0][1]);
  if (/<calcext:conditional-format[\s>]/.test(x)) ctx.issues.push(SHEET_WARN[1][1]);
  if (/<draw:object[\s>]/.test(x)) ctx.issues.push(PART_WARN[0][1]);
  if (/<draw:image[\s>]/.test(x)) ctx.issues.push(PART_WARN[2][1]);
  if (/<office:annotation[\s>]/.test(x)) ctx.issues.push(PART_WARN[3][1]);
}

// XLS/XLSB/ODS: SheetJS reads values + formulas (no VBA), rebuilt as an ExcelJS book so convert() stays the single path.
async function legacy(u8, ctx) {
  const mod = await import('xlsx').catch(() => fail(E.lib));
  const X = mod.read ? mod : mod.default;
  let wb;
  try {
    wb = X.read(u8, { type: 'array', cellFormula: true, cellNF: true, cellText: false, cellDates: false, cellStyles: false, cellHTML: false, bookVBA: false, sheetRows: L.rows + 1 });
  } catch (e) { fail(/password|encrypt|protect/i.test(e?.message) ? E.encrypted : E.broken); }
  if (!wb?.SheetNames?.length) fail(E.empty);
  if (wb.SheetNames.length > L.sheets) fail(E.limit('عدد الأوراق'));
  ctx.issues.unshift(W.legacy);

  const book = new Excel.Workbook(), errs = new Set();
  if (wb.Workbook?.WBProps?.date1904) book.properties.date1904 = true;
  let mergeArea=0, cells = 0, merges = 0, arrays = 0;
  wb.SheetNames.forEach((n, i) => {
    const s = wb.Sheets[n];
    if (!s) return;
    if (s['!type'] === 'macro' || s['!type'] === 'dialog') fail(E.active);
    if (s['!type'] === 'chart') return ctx.issues.push(PART_WARN[1][1]);
    if (s['!fullref']) fail(E.limit('عدد الصفوف'));
    if (s['!ref'] && X.utils.decode_range(s['!ref']).e.c >= L.cols) fail(E.limit('عدد الأعمدة'));
    const keys = Object.keys(s).filter(k => k[0] !== '!'), mg = s['!merges'] || [];
    if ((cells += keys.length) > L.cells) fail(E.limit('عدد الخلايا'));
    if ((merges += mg.length) > L.merges) fail(E.limit('عدد الخلايا المدمجة'));
    if (mg.some(m => m.e.r >= L.rows || m.e.c >= L.cols)) fail(E.limit('عدد الصفوف'));

    let ws, name = sheetName(n, i);
    try { ws = book.addWorksheet(name); } catch { ws = book.addWorksheet(`Sheet${i + 1}_${book.worksheets.length + 1}`); ctx.issues.push(W.rename); }
    const h = wb.Workbook?.Sheets?.[i]?.Hidden;
    if (h) ws.state = h === 2 ? 'veryHidden' : 'hidden';
    for (const k of keys) {
      const c = s[k];
      if (!c || c.t === 'z') continue;
      const { r, c: col } = X.utils.decode_cell(k), cell = ws.getCell(r + 1, col + 1);
      const v = c.t === 'e' ? { error: SHEETJS_ERR[c.v] || '#N/A' } : c.v;
      if (c.f) {
        cell.value = { formula: String(c.f), result: v ?? undefined };
        if (c.t === 'e') errs.add(`sheet${ws.id}:${r}:${col}`);
        if (c.F) arrays++;
      } else if (v != null) cell.value = v;
      if (typeof c.z === 'string' && c.z !== 'General') cell.numFmt = c.z;
    }
    (s['!cols'] || []).slice(0, L.cols).forEach((x, j) => {
      if (!x) return;
      const w = x.wch ?? (x.wpx ? (x.wpx - 5) / 7 : x.width), cl = ws.getColumn(j + 1);
      if (w > 0) cl.width = w;
      if (x.hidden) cl.hidden = true;
    });
    (s['!rows'] || []).slice(0, L.rows).forEach((x, j) => {
      if (!x) return;
      const ht = x.hpt ?? (x.hpx ? x.hpx * 3 / 4 : 0), rw = ws.getRow(j + 1);
      if (ht > 0) rw.height = ht;
      if (x.hidden) rw.hidden = true;
    });
    for (const m of mg) {
      mergeArea+=(m.e.r-m.s.r+1)*(m.e.c-m.s.c+1);
      if(mergeArea>L.cells)fail(E.limit('مساحة الدمج'));
      if (m.s.r === m.e.r && m.s.c === m.e.c) continue;
      try { ws.mergeCells(m.s.r + 1, m.s.c + 1, m.e.r + 1, m.e.c + 1); } catch { ctx.issues.push(W.merge); }
    }
  });
  if (!book.worksheets.length) fail(E.empty);
  if (arrays) ctx.issues.push(W.array);
  const { snapshot, checks, issues } = convert(book);
  for (const x of checks) x.error = errs.has(`${x.sheet}:${x.row}:${x.col}`);
  return finish(snapshot, checks, issues, ctx);
}

// CSV/TSV: every field is a literal value; numbers only when lossless and without leading zeros.
function text(u8, ext, fname) {
  const issues = [];
  let t, d = ext === 'tsv' ? '\t' : null;
  if (u8[0] === 0xff && u8[1] === 0xfe) t = new TextDecoder('utf-16le').decode(u8.subarray(2));
  else if (u8[0] === 0xfe && u8[1] === 0xff) t = new TextDecoder('utf-16be').decode(u8.subarray(2));
  else {
    const b = u8[0] === 0xef && u8[1] === 0xbb && u8[2] === 0xbf ? u8.subarray(3) : u8;
    if (b.includes(0)) fail(E.unsupported);
    try { t = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(b); }
    catch { t = new TextDecoder('windows-1256').decode(b); issues.push(W.encoding); }
  }
  const sep = /^sep=([,;\t|])\r?\n/i.exec(t);
  if (sep) { d = sep[1]; t = t.slice(sep[0].length); }
  const rows = parseCsv(t, d || sniff(t), issues);

  const book = new Excel.Workbook(), ws = book.addWorksheet(sheetName(fname.replace(/\.[^.]*$/, ''), 0));
  let inert = 0;
  rows.forEach((row, r) => {
    const xr = ws.getRow(r + 1);
    row.forEach((v, c) => {
      if (v === '') return;
      const cell = xr.getCell(c + 1), m = NUM.exec(v);
      if (m && m[1].length + (m[2]?.length ?? 0) <= 15) { cell.value = Number(v); return; }
      cell.value = v;
      if (/^[=+\-@\d]/.test(v)) cell.numFmt = '@';
      if (/^[=+\-@]/.test(v)) inert++;
      if (/[\r\n]/.test(v)) cell.alignment = { wrapText: true };
    });
  });
  if (inert) issues.push(W.inert(inert));
  const out = convert(book);
  return finish(out.snapshot, out.checks, out.issues, { issues, pivots: 0, macro: false });
}

function sniff(t) {
  const blank = () => ({ ',': 0, ';': 0, '\t': 0 }), lines = [];
  let cur = blank(), q = false;
  for (let i = 0; i < t.length && i < 65536 && lines.length < 20; i++) {
    const ch = t[i];
    if (ch === '"') q = !q;
    else if (q) continue;
    else if (ch === '\n') { lines.push(cur); cur = blank(); }
    else if (ch in cur) cur[ch]++;
  }
  if (!lines.length) lines.push(cur);
  let best = ',', top = 0;
  for (const d of [',', ';', '\t']) {
    const c = lines[0][d], s = c && lines.filter(l => l[d] === c).length * 1e4 + c;
    if (s > top) { top = s; best = d; }
  }
  return best;
}

function parseCsv(t, d, issues) {
  const rows = [];
  let row = [], f = '', q = false, cells = 0, long = false;
  const push = () => {
    if (f.length > L.text) { f = f.slice(0, L.text); long = true; }
    row.push(f); f = '';
    if (row.length > L.cols) fail(E.limit('عدد الأعمدة'));
    if (++cells > L.cells) fail(E.limit('عدد الخلايا'));
  };
  const end = () => { push(); rows.push(row); row = []; if (rows.length > L.rows) fail(E.limit('عدد الصفوف')); };
  for (let i = 0; i < t.length; i++) {
    const ch = t[i];
    if (q) { if (ch !== '"') f += ch; else if (t[i + 1] === '"') { f += '"'; i++; } else q = false; }
    else if (ch === '"' && f === '') q = true;
    else if (ch === d) push();
    else if (ch === '\n' || ch === '\r') { if (ch === '\r' && t[i + 1] === '\n') i++; end(); }
    else f += ch;
  }
  if (q) issues.push(W.quote);
  if (f || row.length) end();
  if (long) issues.push(W.long);
  return rows;
}

// Reject unsafe/external formulas, translate convert() issues to grouped Arabic notes.
function finish(snapshot, checks, raw, ctx) {
  for (const s of Object.values(snapshot.sheets))
    for (const row of Object.values(s.cellData))
      for (const c of Object.values(row)) {
        if (!c.f) continue;
        const f = c.f.replace(/"(?:[^"]|"")*"/g, '""');
        if (EXT_REF.test(f)) fail(E.external);
        if (UNSAFE_FN.test(f) || f.replace(/'(?:[^']|'')*'/g, "''").includes('|')) fail(E.active);
      }
  const groups = new Map();
  for (const x of raw) {
    const m = /^'(.*)'(?:!(\$?[A-Z]+\$?\d+))?: (.*)$/s.exec(x), msg = m?.[3] ?? '';
    if (msg === 'external link') fail(E.external);
    const ar = CONV.find(([re]) => re.test(msg))?.[1] ?? 'ملاحظات استيراد أخرى';
    if (!groups.has(ar)) groups.set(ar, []);
    if (m) groups.get(ar).push(clean(m[1]) + (m[2] ? ' • ' + m[2] : ''));
  }
  const issues = [...ctx.issues];
  if (ctx.macro) issues.unshift(W.macro);
  if (ctx.pivots) issues.push(W.pivots(ctx.pivots));
  for (const [ar, locs] of groups) issues.push(locs.length ? `${ar}: ${locs.slice(0, 5).join('، ')}${locs.length > 5 ? ` و${locs.length - 5} أخرى` : ''}` : ar);
  return { snapshot, checks, issues: [...new Set(issues)], pivots: ctx.pivots, macro: ctx.macro };
}
