# V-FIN2d-c1 — Claude handoff: protected manual retry HTTP bridge

Phase: implementation, ALL PATHS RELEASED to Codex. Base a1538e9; accepted backend ed6986e unchanged. No stage/commit/push, no live/hosting/legacy/tools/ops access.

## Scope delivered

- `app/Http/Controllers/FinanceManualRetryController.php` (new): a thin JSON bridge that calls the real `FinanceManualRetry::head(session, key, id)` and `owner(session, key, id, reason)`. It reads only the body `idempotency_key` (a non-string becomes `''`, which the service refuses) and the Owner `reason` (passed through as mixed). Any other browser field is ignored. The controller does no DB work, no SMTP and no service writes. Locale comes from `?lang=en|ar`.
  - 200 `{id, replayed, message}`. The message `accepted` means a command was accepted, not delivered. `replayed` means no new command was made. The response never states a current delivery state.
  - Errors: a ValidationException with `login` gives 401; any other domain validation gives 422 `{message, errors}`. An AuthorizationException gives 404 when its code is 404 (unknown and out-of-scope look the same), otherwise 403. Any other Throwable gives 503 `{message, outcome: uncertain}` and logs only the exception class; it never claims success or rollback, and the caller keeps the same key.
  - Every controller response sends `Cache-Control: no-store, private`.
- `routes/web.php`: one import and exactly two POST routes, both with ID regex `[1-9][0-9]{0,17}`, inside the existing session groups. Middleware is unchanged (web, session, CSRF, EnsureStaffSession/EnsureOwnerSession):
  - `staff.finance-delivery.retry` at `POST /staff/finance/delivery/{id}/retry`
  - `owner.finance-delivery.retry` at `POST /owner/finance-delivery/{id}/retry`
- `lang/{ar,en}/finance_retry.php`: added the keys `accepted`, `replayed`, `forbidden`, `invalid` and `uncertain`. Existing keys are unchanged.
- `tests/Feature/FinanceManualRetryHttpTest.php` (new, 6 cases). They use a real HTTP login, session and CSRF, the real middleware and the real services, with no mocks of our own code. The only spy is `Log::spy` for the 503 log assertion. The fixture is a persisted, locked approved_change notification with one confirmed failure after 3 automatic attempts, plus one in another department. No SMTP runs.
  1. Head is accepted and extra browser fields have no effect. The same key replays, also after the recipient is later delivered. A new key gets the service's `busy`, then `nothing_to_retry`. One retry, ledger row and audit row each; the attempt count and outbox stay the same.
  2. Owner: a missing, blank, array or over-1000-character reason gives 422. The reason is trimmed and audited. Replaying with the same reason works; a different reason gives `idempotency_conflict`. Unknown gives 404. An Owner session on the staff route gives 401.
  3. Employee and HR get 403 with no effects (and 401 on the Owner route). For the head, another department's notification and an unknown notification give the same 404.
  4. Signed out gives 401. An inactive department gives 403 from the fresh service check. A role change and a suspended account each give 401.
  5. A missing, empty, array, short, too-long or space-containing key gives 422. A missing or wrong CSRF token gives 419. GET gives 405. Unsafe or too-large IDs give 404. All of these leave the data unchanged.
  6. An injected failure on the audit insert gives an uncertain 503, logs the class only and changes nothing. The same key then succeeds exactly once.
- `.github/workflows/mariadb-contract.yml`: added only an initial step and a final command for `--filter='FinanceManualRetryHttpTest'`.

## Local gates (scoped only)

- `php -l` passes for all 5 PHP files; Pint `--test` passes for the same files. `git diff --check` is clean.
- `phpunit --filter FinanceManualRetryHttpTest`: 6 tests, all 6 skipped because there is no local MariaDB. This is NOT acceptance; the cases still need to run on actual MariaDB CI, initial and full.
- Workflow: the 62 old phpunit commands are byte-identical and in the same order. The new total is 64, meaning +2 filters only. The 43 lines containing `rollback` are identical to HEAD.
- The full suite was not run (it is Codex's job after release).

## Limits / not verified

- None of the 6 DB cases has run yet, so fixture constraints (users `suspended` update, version `locked_at`, delivered recipient flip) are unproven until CI.
- Middleware 401 responses come from unchanged EnsureStaffSession/EnsureOwnerSession. Codex verified the real global EnsureIdentityHttp wrapper; the new 401 scenarios call unchanged()/safe(), which do assert the no-store header. Actual HTTP execution still requires MariaDB CI.
- This is a JSON bridge only. No buttons, Blade, JS or UI acceptance. The unknown-manual policy is still refused by the service, and no rate limiting was added.
