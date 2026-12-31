# FIN-V5-FIX-31 — Owner report: from the comprehensive report to workspace figures

Status: `مقترح`. Nothing here is implemented. It changes no total, permission or report until the owner approves it, and the legacy report is not removed before parity (step 4).

## Today

- **Authoritative:** the comprehensive daily report (D-285, `FinanceDailyReportWorkbook`). The Owner reads, per business day (Damascus time), three figures: cash `CRM_CASH`, bank/electronic `CRM_BANK` and operations profit `CRM_PROFIT`, plus optional `CRM_REVENUE`. Each figure is per currency (USD, SYP, IQD, AED, LOCAL), comes from formula results saved in the last successful save only, is frozen per version and is compared with the previous day in the same currency. A missing, error or stale value shows no number, never a zero.
- **Workspace (FIN-V5-29):** the head sends chosen workbooks with the daily report as frozen read-only copies (`finance_workbook_report_copies`). These copies carry no figures for the Owner. Imports do not keep defined names, so the `CRM_*` names cannot be reused as they are.

## Proposed mapping

| Legacy | Workspace source | Rule |
|---|---|---|
| Business date `CRM_REPORT_DATE` | The date of the daily report the copy is sent with | The date comes from the report and is never read from a cell. A date cell, if mapped, must match it, or the figure is refused. |
| `CRM_CASH`, `CRM_BANK`, `CRM_PROFIT`, `CRM_REVENUE` × currency | One approved **figure map** per Finance department: sheet name + cell for each (metric, currency) | Read from the frozen copy at send time. Only a finite number is accepted. An empty, text or error cell, or a missing sheet, gives "no figure", never 0. |
| Approved total | The value stored with the copy (new `finance_workbook_report_figures`: copy, metric, currency, value, sheet, cell, status) | Written in the same freeze transaction as the copy and never recalculated later. |
| Previous-day difference | The same metric and currency from the previous business day's copy figures | Shown only when both days have a figure. |
| Archive | Existing copies and figure rows | Immutable, never deleted. The legacy reports stay readable after any switch. |

The head approves the figure map once, and every change to it is audited and applies only to later reports. Permissions stay as they are: the head chooses the workbooks, the Owner reads, and no employee workbook becomes visible to anyone else.

## Steps

1. **Map (owner + head):** pick the workbook layout and approve the sheet and cell for each metric and currency.
2. **Shadow:** on submission, store the figures from the copy and show them to the Owner **next to** the legacy figures, labelled "workspace (not authoritative)", with the difference. The legacy totals are unchanged.
3. **Reconcile:** N consecutive business days (the owner sets N) where every metric and currency matches the legacy report, or each difference is explained and recorded.
4. **Switch (explicit owner decision only):** the workspace figures become authoritative for new days. The legacy report stays as a read-only archive and is not removed. A rollback means switching the flag back.

## Risks and open questions

- Formula results in a workspace copy are calculated by the browser editor (Univer), not by Excel or ONLYOFFICE. Step 3 is what shows whether they match. Until then, they are not authoritative.
- Needs a migration and a new table (requires approval), plus a figure-map screen for the head.
- Which workbook holds the figures when the head sends several? Proposal: exactly one workbook is marked "carries figures" per report.
- Should employees' workbooks ever feed figures? Proposal: no, only the head's chosen copy.
