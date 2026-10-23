# V-FIN2d: manual financial retry

## V-FIN2d-b local candidate reviewed

Claude9fc1a3f5 completed the majority implementation, a5turn closing pass and a6turn test-only delta covering actual concurrent commands, releasing all paths. Codex independently read the complete new command, full worker diff, AR/EN messages and all18new real-DB cases (including two separate command processes and two worker processes), reviewed the2additive workflow filters and kept60old strict commands and rollback/count guards unchanged. Codex corrected the worker class description to cover both automatic and manual sends; no production behavior was changed by that review.

Full independent local PHP gate run once:2337total,681passed,1656environment-skipped,4595assertions,103346ms. All18new DB cases skipped without MariaDB: this is NOT runtime acceptance. WholePint, Node57/57, Blade cache/clear and diff pass. Exact-source GeneralCI and actualMariaDB initial/full recreation are next. No UI visual changes or FinanceMessage changes, so accepted screen/mail rendering is not being redone.

Explicit limits: only existing approved_change producer is supported; unknown recipients remain refused pending a separate policy decision; a superseded parent cannot be resent or revived, while an unconsumed intent remains historical/pending rather than receiving a new cancellation record. No HTTP/routes/buttons/alerts/newmigration/oldtest/auth/hosting/live change. Fullvisa/Sheet stays in progress.

## V-FIN2d-b registered implementation

Implementation candidate: `FinanceManualRetry::head(session,key,id)` reuses the locked current head scope; `owner(session,key,id,reason)` uses OwnerSessions directly. The canonical ledger payload includes the normalized Owner reason and returns `{id,replayed}`. `finance_notification.manual_retry_requested` audit stores original department, actor and role, bounded Owner reason, recipient/request identifiers, never a delivery-success claim or raw SMTP details. `FinanceDelivery::queueManual()` runs inside the command transaction with the notification locked and queues only confirmed exhausted failures. The existing worker consumes each intent into its next numbered `manual` attempt, preserving requester/time and all original snapshots; failed manual delivery cannot replenish the automatic budget. Actual MariaDB acceptance remains required.

Claude9fc1a3f5 implementation reached its40turn cap, then completed a5turn same-context closing pass and released source. Codex read the complete new command, worker diff, translations and all new tests/workflow;60old strict commands and rollback/migration-count lines preserved. A final bounded test-only delta covers actual concurrent commands (same-key replay and head/Owner contention), in addition to two actual worker processes. No schema, oldtests, auth, FinanceMessage, HTTP/routes/Blade or alert changes. Local DB skips are not evidence of these behaviors.

Owner authorized command/worker/audit as the next bounded slice on2026-10-23 with Claude implementing the majority and Codex reviewing independently. UI/buttons and alerts stay separate. Implementation ownership is in TASK_BOARD. Only the existing supported approved_change producer is covered; no other event producer is invented.

The command targets confirmed `failed_attention` recipients after automatic exhaustion and refuses pending/processing automatic work, delivered, superseded and unknown recipients. Unknown manual eligibility remains unresolved and is not enabled by this slice. Same-key/same-payload replay must work after delivery, with no second intent/audit. Head authorization uses the original notification department and current session/role; Owner command requires an exceptional reason in atomic audit and uses OwnerSessions directly, not the read-only finance recipient Owner access method. Enqueue is durable intent, never an SMTP call or a fake started attempt. A manual failure must not reset automatic budgets or cause automatic re-sending; successful aggregation still requires every required recipient accepted.

## Accepted storage prerequisite, 2026-10-23

Exact source `a1994c135d3b027237809915a82bc576f7115cd4`: [General CI39921097256](https://github.com/alideeb1122/caesar-crm/actions/runs/39921097256) and [MariaDB39921097452](https://github.com/alideeb1122/caesar-crm/actions/runs/39921097452), job120306243522, completed SUCCESS. Actual logs show **25 tests /158 assertions** at07:58:26Z initial,07:59:01Z isolated41 down/up and08:03:53Z full recreation. Every prior gate passed, including sender17/646, tracking9/470, attempt schema68/405, snapshot schema116/704, financeRoutes14/332, entry48/1654 and change46/1476. No new skipped database cases in these strict runs.

This accepts only durable retry-intent storage and rollback/concurrency guarantees, not manual retry commands, authorization, worker consumption, buttons or alerts. Claude implemented the majority and released all paths; Codex independently reviewed schema/newtests/workflow, corrected the oldsender command spacing, ran the full local suite once and checked exact-source CI. All57 old strict commands and19 historical rollback destinations are preserved;49 embedded PHP snippets parse. Local2319/681passed1638environment-skipped4595assertions59330ms, Node57/Pint/Blade/diff pass. No active taskworker/server, no hosting/live DB/mail/account/legacy/toolsops changes. Final acceptance docs are local-only after the tested source; fullvisa/Sheet remains in progress. Earlier local-candidate paragraphs below are historical.

Next register V-FIN2d-b authorized retry command + existing worker consumer with idempotent atomic audit, no employee retry or resend to delivered recipients, and exceptional Owner reason. Then purchasedVuexy controls/server-derived status and separate D185–189 alerts. Do not redo accepted storage/sender/readUI; unknown eligibility requires explicit policy review rather than blind resend.

## Current slice, 2026-10-23

V-FIN2d-a is a persistence prerequisite only, being implemented by Claude and independently reviewed by Codex. Base `c39103856c279e4b3b2e22eae6a1f55a98fd4b8f`; accepted sender `920a006` and tracking `5c3bc60` remain unchanged. No retry command, worker integration or button is accepted by this card yet. Ownership: [TASK_BOARD](TASK_BOARD.md).

Approved behavior comes from D-145/146/152/156/186/187: retry the same frozen event/version/files, never recipients already accepted, scope heads to the notification's original department, and require a reason/audit for exceptional Owner intervention. Employees cannot retry. Acceptance of a retry command is not SMTP success. Unknown outcomes must not be automatically resent. D-185 supersedes earlier personal Owner alert recipients; alert integration remains a separate slice.

Implementation storage is a durable per-recipient retry intent. Enqueuing must not open a delivery attempt: its lease starts only when the worker actually claims it. The future command uses the existing idempotency ledger and atomic audit, and SMTP remains outside authorization/command transactions. The queue must not copy or alter the frozen business event, recipient address or financial payload.

## Local review checkpoint

Claude session `72d1f29b-2734-4bda-b468-e08c3b7ed344` implemented the new migration41,25 real-DB schema cases and additive CI gates, then released all owned paths. Codex independently read the complete new migration/test and reviewed the workflow, correcting a missing space before `--fail-on-skipped` in the existing final sender gate. All57 old strict test commands are byte-identical and in order; all19 old rollback destinations remain, with cumulative offsets adjusted for the added migration and the nested audit step unchanged. All49 embedded PHP snippets parse. No existing migration, production runtime, old test, authorization, view or mail code changed.

Independent full local PHP gate run once:2319total,681passed,1638environment-skipped,4595assertions,59330ms. New25 cases are all MariaDB-dependent and skipped locally, so this is not database acceptance. Whole Pint, Node57/57, Blade cache/clear and diff pass. Actual exact-source MariaDB initial/isolated41/full recreation remains required.

The table enforces required recipient/actor/time, one pending intent per recipient, one consuming attempt per intent, RESTRICT references, mutually exclusive consumption/cancellation and cancellation not before request. Matching recipient/manual trigger/actor/start time, authorization and immutable consumption remain future service obligations, explicitly tested as limitations rather than claimed as schema guarantees. A populated down migration refuses; empty down/up is checked by CI.

## Next integration

After actual MariaDB schema acceptance, register the authorized command and worker consumer, prove replays/concurrent clicks/rollback/lease recovery and supersession against real DB transactions, then integrate purchased Vuexy controls and server-derived progress in AR/EN. Review eligibility for unknown outcomes explicitly rather than enabling blind resend. Existing three automatic attempts must not be reset by a manual request. Preserve delivered recipients and immutable attempt history.

No hosting, live migrations, real SMTP, account changes or legacy access in this task. Full visa and the Sheet remain in progress; the conditional Owner recovery reminder is not due.
