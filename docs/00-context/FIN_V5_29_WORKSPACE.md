# FIN-V5-29 — Finance workspace in Caesar CRM

Status: `منفذ` locally by Claude Code on `feature/finance-v5` (base `695a63b`). Codex reviews, builds and verifies before any release. Feature flag `FINANCE_WORKSPACE_ENABLED` is off by default.

## What exists now

- **Workspace** `staff/finance/workspace` (Finance menu → "Workbooks", only when enabled). V5 staff shell, Arabic RTL and English. Left: "My files" (most recently saved first, search, new blank, import one or many, explicit import-limits panel). Right: open-files tab strip (max 8, per-file state: opening / reading / unsaved / saving / save failed / saved elsewhere / too large / signed out / could not open), the active file's name and save state, its sheet tabs (the editor's own bar under the grid, labelled "sheet tabs belong to …"), import notes and formula-match check, keyboard shortcuts, full screen (Fullscreen API with an in-page fallback).
- **Editor**: one live Univer instance for the active file; other open files are parked snapshots with their active sheet, so switching keeps edits and sheet selection. Imports reuse `tools/finance-lab/app/load.js` unchanged (XLSX, XLSM, XLS, XLSB, ODS, CSV, TSV; 10 MB; zip-bomb, sheet, cell, merge limits; VBA and ribbon parts stripped before parsing, macros never run; external links, data connections, ActiveX/OLE/Excel 4 macros, RTD/WEBSERVICE/CALL/REGISTER/EXEC/IMAGE/STOCKHISTORY and DDE refused). Export reuses `tools.js` `download` (values only for files that came with macros). Not carried over from the lab: local drafts/IndexedDB, live links to local files, VBA preview, manual pivot refresh, sheet merge.
- **Storage**: `finance_workbooks` (migration 96) plus one private file per current content in `storage/app/finance-workbooks-private` (0700/0600, random key, size + SHA-256 checked on every read). The browser keeps nothing in storage. Each account sees only workbooks it created in its current Finance department; another account (same department included) gets 404.
- **Save**: auto-save 3 s after edits stop, on switching files, when the tab is hidden, every 20 s for parked dirty files; explicit "Save now" / Ctrl+S. A save names its base revision; an older base returns 409 and writes nothing; the UI then offers "Reload saved version" or "Keep mine as a new file". Same content keeps the revision. Server re-validates every save: size limit (`FINANCE_WORKSPACE_MAX_BYTES`, default 24 MB, lowered to what `post_max_size` and `memory_limit` allow, see FIX-31), workbook shape, ≤ 64 sheets, ≤ 500 000 cells, the importer's formula rules. 300 workbooks per account.
- **Daily report**: for a FINANCE writer (head) the "My daily report" draft form lists their own workbooks to choose; the preview shows the choice; sending copies each chosen workbook as it is at that moment into its own private file and records it in `finance_workbook_report_copies` in the same freeze transaction. The working file stays editable. Writers of the department and the Owner open the copy read-only (`…/workbooks/{copy}`); there is no save route for a copy. Copies are not mailed. No annual or other user-facing copies exist.
- ONLYOFFICE, the comprehensive daily report, administrative files and every existing route and role are unchanged.

## Build (Codex / release)

```
cd tools/finance-lab/app
npm ci --ignore-scripts
npm run build:crm      # writes public/build/finance-workspace/{workspace.js,workspace.css,manifest.json}
npm run test:crm       # Node checks of crm/state.mjs
```

Output is Git-ignored and refused by CI if tracked. `build-crm.cjs` fails if a file exceeds the release bundle's 16 MB per-file limit or its path rules. Without the build the page says the editor is not installed and loads nothing.

## Release readiness

1. Release build now installs locked dependencies, tests and builds the editor. CI checks the extracted files.
2. MariaDB workflow now includes both Finance workspace tests, 96 migrations and 116 application tables.
3. **SheetJS tarball**: `xlsx` in `package.json` is fetched at build time from `cdn.sheetjs.com` (pinned in `package-lock.json`). Runtime has no CDN; whether a build-time fetch is acceptable needs the owner's decision.
4. **PHP limits on the host**: the real limit is `FinanceWorkbookSnapshot::limit()` = min(configured, `post_max_size` − 256 KB, (`memory_limit` − 32 MB) ÷ 18). The page and the server use the same value. Examples: 128M/8M gives 5.3 MB, 256M/16M gives 12.4 MB, 512M/32M gives the full 24 MB. Snapshots are a form field, so `upload_max_filesize` does not apply. Not checked on cPanel.
5. **Pending verification**: hosted unit and MariaDB tests, the bundle build, Univer API calls used only here (`setActiveSheet` with a worksheet, `addEvent`, en-US locale import), browser behaviour, RTL rendering, accessibility, mobile layout.
6. **Owner questions**: should the Finance head also read (not edit) employees' workbooks or attach them to the report (now: own files only, like a private drive)? Is archive/delete needed in the file list (now: none, nothing is ever deleted)? Should report copies be attached to the director's mail?

## FIN-V5-FIX-31 (2026-12-31, local, uncommitted)

Staging Chrome repairs. Claude implements, Codex reviews.

- **Full screen:** the workspace became a flex column where the grid takes the remaining height. Before, the editor could fall into an `auto` grid row when the banner or notes were hidden, so it had no height and only the header showed. A `ResizeObserver` on the grid box redraws the live editor on every size change (entering, leaving, re-entering, window, banners). The editor is not rebuilt, so edits, selection and the active sheet stay.
- **Capacity:** the fixed 6 MB cap became the host-bound limit above (memory measured with a dense synthetic workbook: about 16 bytes of PHP memory per byte while decoding). Also: `json_validate` before decoding, a refusal that gives the needed and allowed sizes, a 413 shown as "too large", and no truncation. All formula, sheet and cell checks are unchanged.
- **Banners:** every banner has Close. A file's banner stays with that file (`state.mjs visible`) and is cleared by a successful save, by closing that file, by switching files, or by a new import choice. That choice also removes the failed tabs of earlier tries of the same files. The unsaved, failed and conflict states stay on the tab and status line.
- **XLSM:** an always visible hint, plus a confirmation before an XLSM file is read. Macros never run and are not kept, downloads are values-only `.xlsx`, and the original file on the device is unchanged. Without confirmation, only the XLSM files of that choice are skipped.
- **My files:** compact rows with a type badge, the name without extension, date (isolated for RTL) and sheets. The active file has an inline-start bar. Each row has a Rename button, and new blank files get a free name ("New workbook 2"…). **Pin is not added:** it needs a column (migration) or browser storage, and both are excluded. No deletion.
- **Owner report:** separate proposal, not implemented: [FIN_V5_31_OWNER_REPORT_TRANSITION](../01-planning/FIN_V5_31_OWNER_REPORT_TRANSITION.md).

**Macro path:** VBA is never executed, interpreted or emulated. Once the owner lists what each macro does (inputs, outputs, trigger), each need gets its own plan as a reviewed native action: a formula, a template sheet, or a server-side Laravel action with its own permission, validation, audit and tests. No generic macro runtime.
