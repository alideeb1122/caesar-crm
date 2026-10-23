# V-FIN2d: manual financial retry

## Current slice, 2026-10-23

V-FIN2d-a is a persistence prerequisite only, being implemented by Claude and independently reviewed by Codex. Base `c39103856c279e4b3b2e22eae6a1f55a98fd4b8f`; accepted sender `920a006` and tracking `5c3bc60` remain unchanged. No retry command, worker integration or button is accepted by this card yet. Ownership: [TASK_BOARD](TASK_BOARD.md).

Approved behavior comes from D-145/146/152/156/186/187: retry the same frozen event/version/files, never recipients already accepted, scope heads to the notification's original department, and require a reason/audit for exceptional Owner intervention. Employees cannot retry. Acceptance of a retry command is not SMTP success. Unknown outcomes must not be automatically resent. D-185 supersedes earlier personal Owner alert recipients; alert integration remains a separate slice.

Implementation storage is a durable per-recipient retry intent. Enqueuing must not open a delivery attempt: its lease starts only when the worker actually claims it. The future command uses the existing idempotency ledger and atomic audit, and SMTP remains outside authorization/command transactions. The queue must not copy or alter the frozen business event, recipient address or financial payload.

## Remaining integration

## Local review checkpoint

Claude session `72d1f29b-2734-4bda-b468-e08c3b7ed344` implemented the new migration41,25 real-DB schema cases and additive CI gates, then released all owned paths. Codex independently read the complete new migration/test and reviewed the workflow, correcting a missing space before `--fail-on-skipped` in the existing final sender gate. All57 old strict test commands are byte-identical and in order; all19 old rollback destinations remain, with cumulative offsets adjusted for the added migration and the nested audit step unchanged. All49 embedded PHP snippets parse. No existing migration, production runtime, old test, authorization, view or mail code changed.

Independent full local PHP gate run once:2319total,681passed,1638environment-skipped,4595assertions,59330ms. New25 cases are all MariaDB-dependent and skipped locally, so this is not database acceptance. Whole Pint, Node57/57, Blade cache/clear and diff pass. Actual exact-source MariaDB initial/isolated41/full recreation remains required.

The table enforces required recipient/actor/time, one pending intent per recipient, one consuming attempt per intent, RESTRICT references, mutually exclusive consumption/cancellation and cancellation not before request. Matching recipient/manual trigger/actor/start time, authorization and immutable consumption remain future service obligations, explicitly tested as limitations rather than claimed as schema guarantees. A populated down migration refuses; empty down/up is checked by CI.

## Next integration

After actual MariaDB schema acceptance, register the authorized command and worker consumer, prove replays/concurrent clicks/rollback/lease recovery and supersession against real DB transactions, then integrate purchased Vuexy controls and server-derived progress in AR/EN. Review eligibility for unknown outcomes explicitly rather than enabling blind resend. Existing three automatic attempts must not be reset by a manual request. Preserve delivered recipients and immutable attempt history.

No hosting, live migrations, real SMTP, account changes or legacy access in this task. Full visa and the Sheet remain in progress; the conditional Owner recovery reminder is not due.
