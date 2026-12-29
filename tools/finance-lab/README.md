# Caesar Finance · offline preview

This standalone Arabic spreadsheet preview is excluded from the CRM release builder. It does not authenticate CRM users, sync data to the server or replace the production finance workspace. Open trusted files only. A draft belongs to the current browser profile. Avoid saving drafts on shared devices.

## Build and test

Use Node.js 22+ with npm, Chrome and Edge. From the app directory run

    npm ci --ignore-scripts
    npm run build
    npm test
    npm run portable

The portable command builds dist/Caesar-Finance.html relative to this README and tests the standalone artifact offline in both browsers. Set FINANCE_GUIDE to an approved local PDF path only when a guide should be embedded. Generated files, source workbooks, local guides and browser drafts must stay out of version control.

## Scope

Up to eight open files. Inputs include XLSX, XLSM, XLS, XLSB, ODS, CSV and TSV. Import fidelity varies. VBA never executes. Reconcile results against the original before relying on them. Test fixtures are generated locally. The ExcelJS overrides pin patched unzipper and uuid dependencies. Re-test imports and exports when changing either.
