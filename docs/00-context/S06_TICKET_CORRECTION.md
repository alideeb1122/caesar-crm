# S-06-C1 — Air ticket correction backend

2026-10-27 accepted backend source `ebca621ec447e423916d580b1c71ecef5b8cf497`. GeneralCI40474067957 and MariaDB40474068114/job122087838372 SUCCESS. Base `6d4603e`, previously accepted runtime `f0fc0db`. Claude implemented the majority; Codex reviewed the complete new service/migration, finance integration and tests and fixed test fixtures. Initial relay reached its ten-minute limit; the same session `2fe74767-0d7e-4b04-b559-b7354ff77699` resumed, finished and released ownership. No active writer or hosting deployment.

## Contract and scope

Sources: [reservations workflow](../01-planning/RESERVATIONS_WORKFLOW_SPEC.md), head correction section; [shared finance contract](S05_TICKET_FINANCE.md); decisions D-050, D-077, D-091, D-145, D-156, D-186 and D-194. No Visa initial-approval workflow is copied to bookings.

- `TicketCorrection::correct` authorizes the current prepared active RESERVATIONS head within the ticket's original department. Employees, HR and other department heads are denied. Owner exceptional correction is not implemented by this staff command.
- Reuses `TicketInput` and exact ordinary/refund computations. Requires a reason, real normalized difference, expected current version and a stable idempotency key. Unchanged inactive suppliers retain their saved name; newly selected suppliers must be active.
- Saves the ticket, fare lines, immutable before/after revision, completed command, safe audit reference, outbox event and new financial notice atomically. Public ID, creator, original department and creation metadata remain unchanged. A replay returns the original correction version, even after later corrections.
- Additive migration `2026_10_27_000054_create_reservation_revisions_table.php`: real restrictive ticket/command/actor FKs, unique command and per-ticket version transitions, JSON/reason/version checks, populated rollback refusal. Ground reference is deferred until its real parent table exists.
- Financial `approved_change` notices freeze the corrected record, changed values, actor/reason/time, recipients and the same active private file set. Previous notice payloads are not rewritten. Latest ticket financial state, correction retry eligibility and failure alerts use the saved revision. Visa checks remain intact.
- Review caught an existing readiness assumption that would indefinitely hold a correction using files scanned before the correction. `TicketFinancePreparation` now compares availability with file upload time instead of notification creation time; pending/quarantined/private path/hash checks remain. Regression covers delivery without rescanning using scripted SMTP, not a network server.

## Verification so far

Final acceptance: strict new correction/schema gate24tests/719assertions initially and after full recreation; isolated54 rollback/recreate combined gate75tests/2420assertions. Old creation51/1701, screens/files34/588, schema87/726 and every existing Visa/identity/finance gate passed. Full rollback removed revision table; full recreation restored54migrations. GeneralCI also succeeded, including secret scan, PHP/JS quality and production bundle build without deployment. Links: [General](https://github.com/alideeb1122/caesar-crm/actions/runs/40474067957), [MariaDB](https://github.com/alideeb1122/caesar-crm/actions/runs/40474068114).

Local independent Node25/25, Pint, Blade compile/clear and diff checks passed. Full local PHP was NOT green: default128MiB hit an existing oversized bundle fixture; retry with512MiB completed866passing/5602assertions,1929DBskips and one unrelated existing bundle CLI assertion failed because the Windows child PHP emits `Module zip is already loaded`. No runtime workaround or test weakening was added; the exact source passed the Linux GeneralCI gate. The narrower139/227 suite was green locally. Local DB skips are not substituted for the actual strict MariaDB results above.

First candidate `48f8d4f`: general CI40473293659 succeeded. MariaDB40473293679/job122085313181 migrated54 and passed old schema87/726, creation51/1701 and screens/files34/588. Correction happy-path assertions ran, then its test cleanup failed on the genuine self-FK from a correction notice to its previous notice; remaining cases inherited dirty fixtures. Fixed test-only cleanup to delete newest notices first, without disabling FKs or changing runtime/constraints; all gates will rerun.

Second candidate `f5c6ad5`: generalCI40473719354 succeeded; realMariaDB40473719302 ran24new tests/714assertions with one fixture failure: the foreign-department case assumed another department already existed. All other new cases passed. Fixed it to create its own department through the real Owner department service; no runtime or authorization weakening.

- Independently rerun selected PHP suite: 139 passing tests / 227 assertions, 24 MariaDB-dependent tests skipped locally. Skips are NOT persistence acceptance.
- External workflow verifier confirms every prior strict gate and SQL assertion retained, with only expected migration54 rollback offsets/counts plus additive correction gates.
- Four synthetic correction email renders, AR/EN at320 and1000px, no horizontal overflow or missing embedded logo; Arabic mobile visually inspected. No account, live DB, SMTP delivery or mailbox test.
- Real MariaDB initial schema/service, isolated54 rollback/recreation and full reset/recreation, plus every existing gate, succeeded as recorded above. Candidate-era fixture failures below remain historical evidence, not current blockers.

## Not included or activated

No routes or correction UI, no attachment addition/removal in correction, no Owner exception, ground transport or full-cycle acceptance. No hosting upload, live DDL, accounts, scanner or actual email. Reservation files remain pending_scan until genuine availability; no unscanned Staging bypass has been approved or implemented.

Next: reuse the existing Vuexy form for correction and logical attachment changes, including an explicit Owner exception path where authorized, before ground transport and end-to-end hosted testing. Amount comparison cells currently rely on the separately displayed currency; strengthen before/after currency display when linking the correction UI. Backend acceptance is not whole-department acceptance.
