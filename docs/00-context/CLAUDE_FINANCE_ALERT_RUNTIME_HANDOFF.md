# Claude handoff: V-FIN2e-b runtime failure alerts and resolution

Codex closing note, 2026-10-23: exact5790847 accepted by GeneralCI39974249389/MariaDB39974249342 job120484608272 SUCCESS,15realDBcases590assertions initial/fullrecreation, alloldgatespass. Independently reviewed all changes; repaired new fixture explicit third refusal/reconnect, transport stop before application teardown, mismatched-event setup and valid supersession cleanup. No runtime/oldassertion weakening. This historical Claude handoff is superseded for current acceptance by S03_FINANCE_ALERTS.md; all paths remain released. No UI/Push/otherproducers/hosting/fullvisa acceptance.

Task V-FIN2e-b, implementation by Claude for independent Codex review/gates/landing. Base `42b18b7`. No commit, push, branch change, live database, SMTP, hosting or `tools/ops` access.

## Changed paths

- New `app/Finance/FinanceAlerts.php`: the single alert domain service (`reconcile`, `record`, `resolve`).
- `app/Finance/FinanceDelivery.php`: constructor gets `FinanceAlerts`; `deliverDue()` calls `$this->alerts->reconcile($limit)` once, after the expired/due loop. No change to the worker's policies, lease, order, budget, content, counts or SMTP handling.
- New `lang/{ar,en}/finance_alerts.php`: title and summary (public request reference only).
- New `tests/Feature/FinanceAlertsTest.php`: 12 methods, 15 cases (one 4-case provider).
- `tests/Feature/FinanceDeliveryTest.php`, `tests/Feature/FinanceManualRetryTest.php`: teardown only adds `user_notifications` then `notification_events` deletes before the financial parents. No assertion or fixture changes.
- `.github/workflows/mariadb-contract.yml`: two additive `FinanceAlertsTest` filter calls only, one after the initial `FinanceAlertSchemaTest` step and one after it in the full-recreation block. No other lines touched.

## Chosen contract

Decoupled from the completion transaction. Alerts are reconciled after every completion committed and after SMTP, each `record`/`resolve` in its own transaction. The service refuses to run inside any caller transaction (`finance_alert_invalid_context`). It is only called from `deliverDue()` after the send loop, never from the transport or `held()`.

Why not inside `complete()`: an inbox insert takes FK shared locks on `users` (and the event insert on `departments`) while holding the notification. The head commands take user, then department (X when writing), then notification. That would be a lock cycle. A deadlock there would roll back the delivery outcome, and once retries ran out the attempt would end as lease-expired unknown. That is the lost-outcome case.

Recovery and honesty: everything is derived from durable delivery rows. The trigger is the budget-th automatic attempt closed `failed`, which is an immutable historical fact, so a worker that stopped between completion and reconciliation is caught up by the next run, including after a later manual queue. If an alert fails to persist, the exception propagates out of `deliverDue()`: the command fails honestly, and the delivery outcomes have already been committed. Nothing is swallowed and no events are dropped.

Lock order:

- **`record`**: candidate users by PK `FOR SHARE` (bounded: original-department heads plus the creator), then the department `FOR SHARE`, then the notification `FOR UPDATE`, recipients and attempts `FOR SHARE`, the event `FOR UPDATE`, then the inserts. Identity rows come before the notification, as in the commands, so there is no cycle. If the fresh eligible set differs from the locked set, the round restarts. After 3 rounds it fails with `finance_alert_recipients_unstable`. Laravel transaction attempts=3 handle deadlocks; no SMTP is involved.
- **`resolve`**: notification, recipients, attempts, event (the worker order). No identity locks.

Recording:

- Applies only to `approved_change` with a locked version, not superseded.
- An open event is written once, with `occurred_at` set to the earliest exhausting failure's `finished_at`.
- Recipients are active users whose role is not owner, and who are either the creator (any department or role) or a system `department_head` currently in the original department. Deduplicated.
- Owner, other-department heads and HR are excluded unless they are the active creator. A suspended or terminated creator is excluded.
- With no eligible recipient the event is still stored, with zero rows.
- Rows are never moved or added on a later replay or role change (`exists`).

Row content:

- Path: a head of the original department gets `staff.finance-delivery.show` (`/staff/finance/delivery/{id}`); anyone else gets the creator's `staff.visa-requests.show` (`/staff/visa/requests/{publicId}`). Relative paths that grant nothing.
- Title key `finance_alerts.delivery_failed`.
- Summary in the user's `preferred_locale`, containing only the public request reference.
- Priority `critical`.

Resolution:

- Only for an existing open event.
- The notification must be `delivered` and every recipient `delivered`.
- The given attempt must be the last-closed delivered attempt of this notification's recipients, with `finished_at >= occurred_at`.
- Sets `resolved_at` (that attempt's `finished_at`) and `resolved_by_attempt_id` once. `occurred_at`, inbox ids, contents and `read_at` are preserved. No success notice, no deletion.
- Refusal codes: `no_event`, `already_resolved`, `superseded`, `not_delivered`, `attempt_mismatch`.
- If the stored event's kind, source or department does not match the notification, it throws `finance_alert_inconsistent` instead of trusting the FK.

Manual queueing, reading, unknown and partial states never resolve.

## Gates run (targeted only)

- `phpunit --filter FinanceAlertsTest`: 15 tests, all environment-skipped locally (no MariaDB). **Not acceptance; never executed against a database.**
- `pint --test` on the 7 changed or new PHP files: pass.
- `git diff --check`: pass.
- `php -l` on the service: pass.

Full suite, Node/Blade and actual strict CI: Codex.

## Limits and open points for Codex/user

1. Policy not specified, so it was not invented: heads of an original department that is now inactive still receive the alert. Flagged for decision.
2. The reconcile candidate scan has no dedicated index over attempts. Fine at current scale; revisit if attempts grow large.
3. Alerts are written at the end of the same worker run, not inside the completing transaction.
4. The concurrency test spawns two real processes against `crm_ci_test`, the same pattern as the accepted worker test.
5. The resolution-refusal and foreign-department cases use fixture updates (reopening an event, inserting a mismatched event) only to exercise the service's own checks.
6. Not done: notification center UI, read endpoints, Push/sound, other producers, retention. Full visa acceptance is not claimed.

All owned paths are released.
