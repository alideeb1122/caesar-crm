// importer.js — loaded ExcelJS (xlsx) workbook -> Univer IWorkbookData snapshot + formula checks.

// ExcelJS ValueType enum values (no import, keeps module dependency-free).
const VT = { Null: 0, Merge: 1, Number: 2, String: 3, Date: 4, Hyperlink: 5, Formula: 6, SharedString: 7, RichText: 8, Boolean: 9, Error: 10 };
// Default Office theme, in Excel's theme-index order (lt1, dk1, lt2, dk2, accent1..6).
const THEME = ['FFFFFF', '000000', 'E7E6E6', '44546A', '4472C4', 'ED7D31', 'A5A5A5', 'FFC000', '5B9BD5', '70AD47'];
const B8 = '000000 FFFFFF FF0000 00FF00 0000FF FFFF00 FF00FF 00FFFF';
const INDEXED = `${B8} ${B8} 800000 008000 000080 808000 800080 008080 C0C0C0 808080 9999FF 993366 FFFFCC CCFFFF 660066 FF8080 0066CC CCCCFF 000080 FF00FF FFFF00 00FFFF 800080 800000 008080 0000FF 00CCFF CCFFFF CCFFCC FFFF99 99CCFF FF99CC CC99FF FFCC99 3366FF 33CCCC 99CC00 FFCC00 FF9900 FF6600 666699 969696 003366 339966 003300 333300 993300 993366 333399 333333 000000 FFFFFF`.split(' ');
const BORDER = { thin: 1, hair: 2, dotted: 3, dashed: 4, dashDot: 5, dashDotDot: 6, double: 7, medium: 8, mediumDashed: 9, mediumDashDot: 10, mediumDashDotDot: 11, slantDashDot: 12, thick: 13 };
const HA = { left: 1, center: 2, centerContinuous: 2, right: 3, justify: 4, distributed: 6 };
const VA = { top: 1, middle: 2, bottom: 3 };

const isEmpty = o => !o || Object.keys(o).length === 0;
const serial = (d, d1904) => d.getTime() / 864e5 + 25569 - (d1904 ? 1462 : 0);

function rgb(c) {
  if (!c) return;
  let hex = typeof c.argb === 'string' ? c.argb.slice(-6) : c.theme != null ? THEME[c.theme] : c.indexed != null ? INDEXED[c.indexed] : undefined;
  if (!hex || !/^[0-9a-f]{6}$/i.test(hex)) return;
  const t = c.tint || 0;
  if (t) hex = hex.match(/../g).map(h => { const v = parseInt(h, 16); return Math.round(t < 0 ? v * (1 + t) : v + (255 - v) * t).toString(16).padStart(2, '0'); }).join('');
  return { rgb: '#' + hex.toUpperCase() };
}

function fontStyle(f, s) {
  if (!f) return s;
  if (f.name) s.ff = f.name;
  if (f.size) s.fs = f.size;
  if (f.bold) s.bl = 1;
  if (f.italic) s.it = 1;
  if (f.underline && f.underline !== 'none') s.ul = { s: 1 };
  if (f.strike) s.st = { s: 1 };
  if (f.vertAlign) s.va = f.vertAlign === 'superscript' ? 3 : f.vertAlign === 'subscript' ? 2 : 1;
  const cl = rgb(f.color);
  if (cl) s.cl = cl;
  return s;
}

function toStyle(st, fallbackFmt) {
  const s = fontStyle(st.font, {}), fl = st.fill, b = st.border, a = st.alignment;
  const bg = fl && (fl.type === 'pattern' ? fl.pattern !== 'none' && rgb(fl.fgColor || fl.bgColor) : fl.type === 'gradient' && rgb(fl.stops?.[0]?.color));
  if (bg) s.bg = bg;
  if (b) {
    const bd = {};
    for (const [k, u] of [['top', 't'], ['bottom', 'b'], ['left', 'l'], ['right', 'r']]) {
      const e = b[k];
      if (e && BORDER[e.style]) bd[u] = { s: BORDER[e.style], cl: rgb(e.color) || { rgb: '#000000' } };
    }
    if (!isEmpty(bd)) s.bd = bd;
  }
  if (a) {
    if (HA[a.horizontal]) s.ht = HA[a.horizontal];
    if (VA[a.vertical]) s.vt = VA[a.vertical];
    if (a.wrapText) s.tb = 3;
    if (a.textRotation === 'vertical') s.tr = { a: 0, v: 1 };
    else if (typeof a.textRotation === 'number' && a.textRotation) s.tr = { a: a.textRotation, v: 0 };
  }
  const n = st.numFmt || fallbackFmt;
  if (n && n !== 'General') s.n = { pattern: n };
  return isEmpty(s) ? undefined : s;
}

function richDoc(runs) {
  let ds = '';
  const textRuns = [], paragraphs = [];
  for (const r of runs) {
    const t = String(r.text ?? '').replace(/\r\n?|\n/g, '\r'), st = ds.length;
    ds += t;
    const ts = fontStyle(r.font, {});
    if (t && !isEmpty(ts)) textRuns.push({ st, ed: ds.length, ts });
  }
  for (let i = 0; i < ds.length; i++) if (ds[i] === '\r') paragraphs.push({ startIndex: i });
  paragraphs.push({ startIndex: ds.length });
  return { id: 'd', documentStyle: {}, body: { dataStream: ds + '\r\n', textRuns, paragraphs, sectionBreaks: [{ startIndex: ds.length + 1 }] } };
}

function scalar(v, d1904) {
  if (v == null) return null;
  if (v instanceof Date) return serial(v, d1904);
  if (typeof v === 'object') {
    if (v.error) return v.error;
    if (v.richText) return v.richText.map(r => r.text).join('');
    return 'text' in v ? scalar(v.text, d1904) : null;
  }
  return v;
}

// External workbook refs: [1]Sheet!A1, '[Book.xlsx]Sheet'!A1, 'C:\dir\[Book.xlsx]Sheet'!A1, [1]!Name.
const isExternal = f => /\[[^\[\]]+\][^\[\]!(),]*!/.test(f.replace(/"(?:[^"]|"")*"/g, '""'));

export function convert(book) {
  if (!book || !Array.isArray(book.worksheets)) throw new TypeError('convert expects a loaded ExcelJS xlsx workbook');
  const d1904 = !!book.properties?.date1904;
  const checks = [], issues = [], sheets = {}, sheetOrder = [], names = new Set();

  for (const ws of book.worksheets) {
    const id = 'sheet' + ws.id;
    let name = ws.name, k = 2;
    while (names.has(name.toLowerCase())) name = `${ws.name} (${k++})`;
    if (name !== ws.name) issues.push(`'${ws.name}': duplicate sheet name renamed to '${name}'`);
    names.add(name.toLowerCase());
    const at = addr => `'${ws.name}'!${addr}`;

    const cellData = {}, rowData = {}, columnData = {};
    let maxR = ws.rowCount || 0, maxC = ws.columnCount || 0;

    for (let r = 1; r <= (ws.rowCount || 0); r++) {
      const row = ws.findRow(r);
      if (!row) continue;
      if (row.height || row.hidden) rowData[r - 1] = { ...(row.height && { h: Math.round(row.height * 4 / 3) }), ...(row.hidden && { hd: 1 }) };
      row.eachCell({ includeEmpty: true }, (cell, c) => {
        if (cell.isMerged && cell.master !== cell) return; // merged slave
        const v = cell.value, d = {};
        const rich = runs => { d.v = runs.map(x => x.text ?? '').join(''); d.t = 1; d.p = richDoc(runs); };
        switch (cell.type) {
          case VT.Number: d.v = v; d.t = 2; break;
          case VT.String: d.v = v; d.t = 1; break;
          case VT.SharedString: d.v = typeof v === 'string' ? v : cell.text; d.t = 1; break;
          case VT.Boolean: d.v = v; d.t = 3; break;
          case VT.Date: d.v = serial(v, d1904); d.t = 2; break;
          case VT.Error: d.v = v.error; d.t = 1; break;
          case VT.RichText: rich(v.richText); break;
          case VT.Hyperlink:
            if (v.text?.richText) rich(v.text.richText); else { d.v = String(v.text ?? ''); d.t = 1; }
            if (v.hyperlink) issues.push(`${at(cell.address)}: hyperlink target not imported`);
            break;
          case VT.Formula: {
            let f;
            try { f = cell.formula; } catch { f = undefined; }
            checks.push({ sheet: id, row: r - 1, col: c - 1, expected: scalar(cell.result, d1904) });
            if (!f) { issues.push(`${at(cell.address)}: ${v.sharedFormula ? 'shared formula master missing' : 'formula text missing'}`); break; }
            if (/\bGETPIVOTDATA\s*\(/i.test(f)) issues.push(`${at(cell.address)}: GETPIVOTDATA`);
            if (isExternal(f)) issues.push(`${at(cell.address)}: external link`);
            if (v.shareType === 'array') issues.push(`${at(cell.address)}: array formula imported as regular formula`);
            f = f.replace(/_xlfn\.|_xlws\.|_xlpm\./g, '');
            d.f = f.startsWith('=') ? f : '=' + f; // no v: Univer computes, cached result lives in checks
            break;
          }
        }
        const s = toStyle(cell.style || {}, cell.type === VT.Date ? 'yyyy-mm-dd' : undefined);
        if (s) d.s = s;
        if (isEmpty(d)) return;
        (cellData[r - 1] ||= {})[c - 1] = d;
        if (c > maxC) maxC = c;
      });
    }

    (ws.columns || []).forEach((col, i) => {
      if (!col) return;
      const e = {};
      if (col.width) e.w = Math.round(col.width * 7 + 5);
      if (col.hidden) e.hd = 1;
      if (!isEmpty(e)) columnData[(col.number || i + 1) - 1] = e;
    });

    const mergeData = Object.values(ws._merges || {}).map(m => {
      const { top, left, bottom, right } = m.model || m;
      maxR = Math.max(maxR, bottom); maxC = Math.max(maxC, right);
      return { startRow: top - 1, startColumn: left - 1, endRow: bottom - 1, endColumn: right - 1 };
    });

    const view = ws.views?.[0] || {}, fz = (ws.views || []).find(x => x.state === 'frozen');
    const xs = fz?.xSplit || 0, ys = fz?.ySplit || 0;
    sheetOrder.push(id);
    sheets[id] = {
      id, name,
      tabColor: rgb(ws.properties?.tabColor)?.rgb || '',
      hidden: ws.state && ws.state !== 'visible' ? 1 : 0,
      rowCount: Math.max(100, maxR + 50),
      columnCount: Math.max(26, maxC + 10),
      zoomRatio: 1,
      freeze: { xSplit: xs, ySplit: ys, startRow: ys || -1, startColumn: xs || -1 },
      scrollTop: 0, scrollLeft: 0,
      defaultRowHeight: Math.round((ws.properties?.defaultRowHeight || 15) * 4 / 3),
      defaultColumnWidth: Math.round((ws.properties?.defaultColWidth || 8.43) * 7 + 5),
      mergeData, cellData, rowData, columnData,
      showGridlines: view.showGridLines === false ? 0 : 1,
      rightToLeft: view.rightToLeft ? 1 : 0,
    };
  }

  const snapshot = { id: 'lab', name: 'lab', appVersion: '0.10.0', locale: 'enUS', styles: {}, sheetOrder, sheets, resources: [] };
  return { snapshot, checks, issues };
}
