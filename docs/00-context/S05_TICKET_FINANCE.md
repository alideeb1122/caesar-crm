# S-05-F1 — Air ticket creation finance integration

Status: accepted on exact runtime `f0fc0dbc27e74fb44623722023f64857a451864d`. Not deployed.

## Scope and ownership

Base runtime `8c35df0`, documentation base `a7d8f95`. Claude session `f10b88fe-48dd-4f40-86aa-270656ae0e31` implemented the majority; first run timed out at 18 minutes, a bounded resumed run finished with an explicit incomplete report. Codex owns review/completion now; no active implementer.

- A creation `request` notice freezes ticket values, ordinary/refund result, stored category fares, names/locale, recipients and file identities in the ticket transaction. No department-head approval is added. Missing required recipients is a visible pre-save validation error; SMTP is never called by save.
- Migration 53 extends shared finance with typed ticket/file foreign keys and exclusive ownership checks, same-ticket links, a preparation inspection marker, and the reservations alert source. It does not change old migration files. Populated rollback refuses ticket finance state.
- Booking notices wait queued with no due time while files are not genuinely available. Preparation checks owned private bytes/hash/type and metadata and schedules a ready notice. An inspection marker rotates bounded batches so earlier waiting records do not starve later ready records. Preparation never scans or marks files available and consumes no sending attempt.
- The existing worker/SMTP spool/lease/unknown/retry system is reused. Ticket mail uses creation context rather than Visa approval, and supports ordinary fares plus full/partial refunds. No booking exception for unscanned files is implemented or authorized.
- Reservation heads can use the shared recipient/tracking/manual-retry paths in their original-department scope. Employees see only their ticket's safe delivery state, never recipient addresses. Ticket and shared finance views label file waiting explicitly.

## Verification checkpoint

Independent local scoped PHPUnit: 190 passed / 1048 assertions, 506 MariaDB skips. These skips are not acceptance. Existing form/finance/menu Node suites: 25 passed. Blade cache/clear, changed PHP formatting and whitespace gates passed.

Synthetic mail render check: 12 actual-template views (ordinary/full/partial refund, AR/EN, 320/1000px), long synthetic names/notes and embedded local logo, no horizontal overflow or network/SMTP. AR320 screenshot visually inspected. This is not a real mailbox/client acceptance check.

Codex added real-MariaDB integration scenarios using the existing scripted Symfony SMTP stream (no network SMTP): all five ticket operation variants, pending files/no attempts, immutable content and file bytes, unknown outcome not repeated, and failed-budget/head manual retry on the same notice with alert resolution. Added head/employee/foreign-notice HTTP coverage and financial-write rollback points. These require strict CI before acceptance.

Final acceptance: [General CI40310001924](https://github.com/alideeb1122/caesar-crm/actions/runs/40310001924) and [MariaDB40310001925](https://github.com/alideeb1122/caesar-crm/actions/runs/40310001925), job121528489115, SUCCESS on the exact runtime above. Creation/worker51 tests /1701 assertions passed initial, isolated creation rollback/recreation and full recreation; it also ran in the combined isolated53 suite169/2431. Ticket HTTP/files34/588 passed before and after full recreation. Shared finance schema118/730 passed its three standalone gates; base reservation schema87/726 likewise. All old Visa/identity/finance gates and full rollback/recreation passed; strict gates had no skips or warnings. CLI help for `finance:prepare-ticket-notices --limit=10` was independently verified without executing preparation against a local/live database.

Candidate history (not full acceptance): `69fadf1` / MariaDB40308515812 failed new self-reference creation in migration53. `8676bca` materializes columns/indexes before adding foreign keys and passes migration; MariaDB40309051113 caught a missing selected air_ticket_id when resolving alerts. `60a4e1d` fixes the projection; MariaDB40309487266 passed creation51/1701 and screens/files34/588, then caught mutable query-predicate leakage in one new constraint fixture. `f0fc0db` isolates its builders without changing the SQL constraint or expected failure and is the current candidate (MariaDB40310001925, General40310001924). Every old workflow gate/SQL assertion was mechanically checked against8c35df0; only the expected rollback offsets and total53 changed.

## Remaining boundaries

No live migrations, deployment, account settings or real delivery. New booking files remain pending until a real scanner exists, so this code alone cannot send a newly uploaded booking file on staging. Visa's test-release exception is not inherited. Correction notices and ground transport are not part of this card. A generated email or successful fake SMTP protocol test is not inbox delivery proof.

A user question about extending a per-file head-released, labelled unscanned staging test exception to bookings was sent during verification. No approval has been received and no bypass code is included in this candidate.

Next implementation: the approved correction lifecycle and ground transport, separately. Corrections must explicitly integrate financial supersession/new immutable notices and latest-notice display; the current ticket detail intentionally has only one creation notice. No claim that the reservations department or its hosted workflow is complete.
