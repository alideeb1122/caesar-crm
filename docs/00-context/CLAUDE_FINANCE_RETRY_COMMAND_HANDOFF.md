# V-FIN2d-b — Claude implementation handoff (command + worker)

Phase: implementation, released to Codex for independent review/gates/docs. Base `3422152`. No stage/commit/push, no live DB/SMTP/hosting/legacy/tools-ops access.

## Files (Claude-owned, all now released)

- `app/Finance/FinanceManualRetry.php` (new): `head(session, key, id)` via `FinanceRouteAccess::asHead(session, true)` then scopes by the notification's original `department_id` (404 otherwise) before ledger/state reads; `owner(session, key, id, reason)` via `OwnerSessions::transactionAsCurrent` directly (`asOwner` untouched). Reason: Departments pattern (required/string/max1000, unicode trim). Ledger `command_attempts` type `finance_notification.manual_retry`, scope `finance_notification:{id}`, keyed digest of `{notification[, reason]}`; same key+payload → `replayed=true` (also after delivery), different payload → `idempotency_conflict`. Audit `finance_notification.manual_retry_requested` with actor/role/current dept, original notification dept, Owner reason, recipient/request IDs only. Result `{id, replayed}`.
- `app/Finance/FinanceDelivery.php` (targeted): public `queueManual()` (inside command tx after notification lock; locks recipients by id → attempts → pending requests; fresh DB clock). Refusal codes: `superseded`, `busy` (queued/retry_wait/processing, open attempt, any pending request), `nothing_to_retry` (delivered/unknown only), `state_mismatch` (failed_attention without spent budget + closed failed latest attempt), `unsupported` (non-approved_change or unlocked version, checked in the service). Queues only `failed_attention` recipients, sets them `queued`, aggregates. Worker: `due()`/`claim()`/`aggregate()` include pending manual requests; claim opens one `manual` attempt (actor = requester, scheduled = requested_at, started = fresh now) and consumes the request in the same tx. `complete()`, `held()`, lease/unknown/supersession unchanged; manual failure → `failed_attention` (automatic count stays 3).
- `lang/{ar,en}/finance_retry.php` (new).
- `tests/Feature/FinanceManualRetryTest.php` (new): 18 cases (9 tests + 8 data-driven refusals + 2 data-driven competing-command processes); real services/worker, only SMTP replaced via `FinanceSmtpStream` from `FinanceDeliveryTest.php` (require_once, unchanged).
- `.github/workflows/mariadb-contract.yml`: 2 additive filters (initial step + final recreation). Verified against `3422152`: 60 old phpunit commands byte-identical and in order, 63 rollback/migration-count lines identical.

## Local results

PHP syntax OK (5 files), scoped Pint pass, `git diff --check` clean. `--filter FinanceManualRetryTest`: 18 tests, **all 18 skipped** (no local MariaDB) — not DB evidence. Full suite not run (Codex once after release).

## Not verified / remaining

- All DB behavior needs exact-source strict MariaDB CI (initial + final).
- Competing command processes (review delta): two real PHP children on saved real file sessions at the fixture DB clock, held behind the parent's notification row lock (both proven waiting via PROCESSLIST `for update`) then released: (1) same head session/key -> one new result + one `replayed=true`; (2) head vs Owner with reason, different keys -> one accepted + one `notification` busy; both assert one request/ledger/audit with winner attribution, no attempt, existing 3 automatic attempts unchanged. Needs actual MariaDB CI like everything else.
- Superseded parent with a still-pending request: never sent, request left pending (no cancellation written). Optional cancellation not implemented.
- Unknown-recipient manual policy remains refused/unresolved. UI/buttons/alerts and other producers out of scope.
