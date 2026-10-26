# S-05-F1 — Air ticket creation finance integration

Status: implemented; full CI/MariaDB acceptance pending. Not deployed.

## Scope and ownership

Base runtime `8c35df0`, documentation base `a7d8f95`. Claude session `f10b88fe-48dd-4f40-86aa-270656ae0e31` implemented the majority; first run timed out at 18 minutes, a bounded resumed run finished with an explicit incomplete report. Codex owns review/completion now; no active implementer.

- A creation `request` notice freezes ticket values, ordinary/refund result, stored category fares, names/locale, recipients and file identities in the ticket transaction. No department-head approval is added. Missing required recipients is a visible pre-save validation error; SMTP is never called by save.
- Migration 53 extends shared finance with typed ticket/file foreign keys and exclusive ownership checks, same-ticket links, a preparation inspection marker, and the reservations alert source. It does not change old migration files. Populated rollback refuses ticket finance state.
- Booking notices wait queued with no due time while files are not genuinely available. Preparation checks owned private bytes/hash/type and metadata and schedules a ready notice. An inspection marker rotates bounded batches so earlier waiting records do not starve later ready records. Preparation never scans or marks files available and consumes no sending attempt.
- The existing worker/SMTP spool/lease/unknown/retry system is reused. Ticket mail uses creation context rather than Visa approval, and supports ordinary fares plus full/partial refunds. No booking exception for unscanned files is implemented or authorized.
- Reservation heads can use the shared recipient/tracking/manual-retry paths in their original-department scope. Employees see only their ticket's safe delivery state, never recipient addresses. Ticket and shared finance views label file waiting explicitly.

## Verification checkpoint

Independent local scoped PHPUnit: 190 passed / 1048 assertions, 506 MariaDB skips. These skips are not acceptance. Existing form/finance/menu Node suites: 25 passed. Blade cache/clear, changed PHP formatting and whitespace gates passed.

Codex added real-MariaDB integration scenarios using the existing scripted Symfony SMTP stream (no network SMTP): all five ticket operation variants, pending files/no attempts, immutable content and file bytes, unknown outcome not repeated, and failed-budget/head manual retry on the same notice with alert resolution. Added head/employee/foreign-notice HTTP coverage and financial-write rollback points. These require strict CI before acceptance.

## Remaining boundaries

No live migrations, deployment, account settings or real delivery. New booking files remain pending until a real scanner exists, so this code alone cannot send a newly uploaded booking file on staging. Visa's test-release exception is not inherited. Correction notices and ground transport are not part of this card. A generated email or successful fake SMTP protocol test is not inbox delivery proof.
