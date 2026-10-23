# V-FIN2d-a — Claude handoff: durable manual retry storage (2026-10-23)

Phase: implementation (Claude majority, Codex independent review). Base c391038; accepted sender 920a006 and tracking 5c3bc60 untouched.
Scope is storage only: no command, worker, UI, button, authorization or SMTP change. This does not deliver manual retry.

## Files

- `database/migrations/2026_10_23_000041_create_finance_manual_retries_table.php` (new)
- `tests/Feature/FinanceManualRetrySchemaTest.php` (new)
- `.github/workflows/mariadb-contract.yml` (additive gates and +1 cumulative offsets)
- this file

## Table `finance_manual_retries`

`id`, `finance_recipient_id` (NOT NULL), `actor_user_id` (NOT NULL), `requested_at DATETIME(6)` (NOT NULL),
`delivery_attempt_id` (NULL), `cancelled_at DATETIME(6)` (NULL), generated persistent
`pending_marker = IF(delivery_attempt_id IS NULL AND cancelled_at IS NULL, 1, NULL)`. All IDs BIGINT UNSIGNED, no defaults,
InnoDB utf8mb4_unicode_ci, no string/enum columns, no reason/status/budget/payload/address/file columns.

### Guaranteed by the schema (MariaDB)

1. Recipient, actor and request time required; the request belongs to one fixed `finance_recipients` snapshot.
2. `UNIQUE (finance_recipient_id, pending_marker)`: at most one pending request per recipient, unlimited consumed/cancelled history,
   including under concurrent sessions (peer insert waits on the uncommitted row, then 1062 after commit).
3. `UNIQUE (delivery_attempt_id)`: one attempt consumes at most one request; a request references at most one attempt.
4. `chk_finance_manual_retries_terminal`: never consumed and cancelled together.
5. `chk_finance_manual_retries_cancel_time`: `cancelled_at >= requested_at`.
6. FKs to `finance_recipients`, `users`, `finance_delivery_attempts`, all `ON DELETE/UPDATE RESTRICT`.
7. `down()` refuses a populated table (same as migration 40); empty rollback drops only this table.

### Service obligations (NOT enforced; future command/sender must enforce and test)

- Actor authority: Head of the notification's own original department, or Owner only with the exceptional reason recorded in
  immutable audit (D-186/D-187); no employee retry. The table accepts any user.
- The consuming attempt must have the same recipient, `trigger_kind = 'manual'`, the same actor and `started_at >= requested_at`.
  The schema accepts a mismatched/automatic/earlier attempt (proved by `test_schema_does_not_prove_...`).
- Immutability: identity columns never change; consume/cancel happens once; consumed/cancelled rows are never reopened.
  The schema allows reopening when no other request is pending.
- Same frozen event/version; no retry of delivered recipients; unknown never auto-resends, and whether manual retry after
  `unknown` is allowed is a separate runtime policy review (no decision here).
- Command idempotency via existing `command_attempts`; audit/reason via existing audit storage.
- A pending request is queue intent only: no attempt row is created at request time; the attempt and its lease begin at the
  real SMTP worker claim. SMTP stays outside every auth/command transaction. The row proves neither authorization nor SMTP
  acceptance. D-185 Owner alerts remain separate.

## Tests (25 MariaDB cases)

contract columns (1), indexes/FKs/checks (1), valid rows (6), invalid rows (12: both terminal ×2, cancel before request, negative
reference, impossible dates ×2, missing recipient/actor/attempt, null recipient/actor/time), pending uniqueness with history and
one-attempt-one-request (1), restrict deletes/updates (1), documented schema limits (1), populated rollback refusal (1),
two-connection concurrency (1). Local run: 25 skipped (no MariaDB) — not acceptance.

## CI changes

- Initial: new step `FinanceManualRetrySchemaTest` after the attempt schema step.
- New first isolated step: rollback 1 → table absent, attempts/recipients/users present, 40 migrations; migrate → 41; run test.
- Every later rollback `--step=N` became `N+1` (the inner audit `--step=1` unchanged), so every old destination count
  (39/38/35/34/29/28/22/18/14 and the identity table checks) is identical; every post-recreation count `40` became `41`.
  The attempt isolated step also asserts `finance_manual_retries` is absent.
- Full reset asserts the table is absent; final recreation reruns the new test.

## Not verified

No MariaDB locally: all 25 cases skipped, workflow not executed, YAML not machine-parsed (no parser installed; reviewed by diff).
Full suite not run (Codex runs it once).

All owned paths released to Codex.
