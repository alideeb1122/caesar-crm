# S-02 recovery finish, P4

Codex integration/review checkpoint: full local1261tests/468passed/793environment-skips/3428assertions, Pint/Node21/diff green. Full service/controller/worker/test/view review completed; missing copy keys and stale forgot-link assertion corrected, existing security assertions preserved. Fixed stale-session test fixture to supply required revocation reason/revoker, not weaken DB constraints. Acknowledgement uses current locking reads for set availability/audit idempotence. New one-time buttons have44px targets. Actual public localhost8805 forgot/reset AR/EN and fragment language handoff checked; synthetic actual-Blade code/error views at320/390/1440 no overflow, retry token present/password empty, ack fields onlyCSRF/version/saved. Same licensed layout/brand/fonts/icons, no redesign. No real DB/account/browser credential/SMTP change; print stylesheet reviewed but actual printed output not tested. Backend persistence still requires exact-source strict CI. All Claude path locks released, Codex owns gates/evidence.

2026-10-17 owner explicitly asks finish remaining approved recovery with Claude and keep new licensed Vuexy presentation. Base6fec036, accepted backend runtimec7f6bb5. Implementation ownership and paths in TASK_BOARD.md. No database/schema/role redesign or hosting operation. D-247 Owner requires email link AND unused latest-set backup code atomically; staff D-241 email only; D-248 HR/head reset remains deferred, no administrative bypass. Ordinary unified login has no TOTP. Use existing scopes, audited invalidation, one-attempt bounded SMTP and first-party local Vuexy assets. Codex reviews full diff and runs real MariaDB/HTTP/JS gates before acceptance.

HTTP/UI contract: GET /password/forgot (password.forgot), POST same (password.request); GET /password/reset (password.reset), POST same (password.update); GET /password/done (password.done). Existing mail link /password/reset#token=... unchanged. POST errors re-render reset422 using only request-memory token, no password/code/token flash/session/cache/log. No GET consumes a token. Fragment script strips URL immediately; token only hidden input, no browser storage; locale switch preserves token only through fragment if required. Common views identity.password-recovery.{forgot,reset,done}, locale/direction variables. Reset view token variable resetToken (default empty), optional recovery_code field explains Owner only; do not reveal account role publicly. POST success no login/session grant. Codes GET /owner/recovery-codes name owner.recovery-codes, POST name owner.recovery-codes.issue, authenticated same-owner reauthentication; view owner.recovery-codes uses remaining integer, issuedCodes list default[], issuedVersion integer default0. Direct issuance response only, no raw-secret replay, no session/flash persistence. Provide discoverable same-template link from Owner account/session surface, no role mixing. First-setup code handoff must not repurpose retired TOTP rows or introduce schema; any unmet part must be disclosed rather than claimed complete.

Pending: implementation, independent review, actual DB and visual verification. No live recovery changes.

## Claude A backend handoff (2026-10-17, uncommitted working tree on 6fec036)

Phase: implementation (user override: Claude implements, Codex reviews/gates/lands). Not committed or pushed. No schema, role, env, tools/ops, legacy, view, public or lang writes.

Architecture:
1. `PasswordResetSubjects` is the one shared seam: purpose `staff`|`owner` maps to eligible query (`StaffSessions::staff()` / `OwnerSessions::owners()`), fingerprint, request event and notice event. New distinct events `identity.owner_password_reset` and `identity.owner_password_reset_notice`; staff events unchanged.
2. The staff-only classes are generalized in place and renamed: `StaffPasswordResetToken` -> `PasswordResetToken`, `StaffPasswordResetDelivery` -> `PasswordResetDelivery`, `StaffPasswordResetConsumption` -> `PasswordResetConsumption`. The link payload now authenticates `purpose` (keys purpose/nonce/fingerprint) under the current APP_KEY only, so a staff link can never be read as an Owner link or the reverse. Old tests got a mechanical rename only. `StaffPasswordResetDeliveryTest` now asserts the purpose key and purpose mismatch (deliberate format change). `IdentityMailScheduleTest` counts 3 delivery schedules instead of 2.
3. `PasswordResetRequests::request()` stays staff-only. New `requestOwner()` uses the same transaction, caps (60 s / 5 per hour) and revocation. It queues only while the Owner has an unused code in the newest set, because a link without a code is useless under D-247.
4. `PasswordResetConsumption::consume(token, password, ?recoveryCode)`: the link purpose decides the flow. For an Owner link, the code is pre-checked without locks, then spent inside the same transaction under user -> reset row -> recovery_codes locks, with time read after the locks. Token use, code use, password update, revocation of all sessions and other links, audits (Owner `user.password_reset` adds `recovery_code_used: true`) and the notice outbox row all commit or roll back together. No session is granted. The staff API call without a code still rejects every Owner link.
5. `OwnerRecoveryCodeUsage` (hash/usable/consumeLocked) is separate because `OwnerRecoveryCodesTest` pins `OwnerRecoveryCodes` to session-only public methods.
6. `PasswordResetNoticeDelivery` handles both notice types with one generic text.
7. HTTP: `PasswordRecoveryController` and `OwnerRecoveryCodesController` follow the fixed contract. The `password` and `password/*` paths are added to `EnsureIdentityHttp` and to the bootstrap exception no-store/no-referrer list. Throttles: RateLimiter on the default (file) cache, keys are SHA-256 digests. Request: 10 per IP and 5 per account code per 15 min, silently generic. Reset: 30 per IP and 10 per link per 15 min, returning 429 and keeping the token in the response. Ten tries per link therefore bound Owner code guessing. Unknown, ineligible, throttled and failed requests get the same redirect and status. Infrastructure exceptions log only the class name.
8. CLI: `identity:deliver-password-recovery --limit=10` (1..100, applied to each worker) runs link delivery then notice delivery and prints only counts or a fixed error. It is scheduled every minute on staging only with `withoutOverlapping(10)`.
9. First setup: `OwnerController` home passes `recoveryCodesRemaining` (int). B's home view shows the setup prompt at 0. The sessions page links to `owner.recovery-codes`.

Interface mismatches for B/Codex:
- Missing `password_recovery` keys: `mismatch`, `throttled`, `unavailable`. They currently render as raw keys. `login.invalid_input` is reused for bounded-input errors.
- `VuexyAuthPresentationTest` (2 cases) fails because B's login view now has a `forgot` link, which an old assertion forbids. That presentation test needs Codex/B adjustment. It is not a backend issue.
- Error field keys: `password_recovery`, `password`, `password_confirmation`, `recovery_code` (reset); `account_code` (request); `credentials` (codes).

Not verified locally: no MariaDB on this machine, so all DB suites skipped (1256 tests: 465 passed, 789 skipped, 2 failed as above). Non-DB `PasswordRecoveryGuardTest`/`PasswordRecoveryCommandTest`/schedule tests pass (22). Pint and `git diff --check` pass. New DB suites (`OwnerPasswordResetTest`, `PasswordRecoveryHttpTest`, `OwnerRecoveryCodesHttpTest`) have never executed. They need the real MariaDB CI and are registered at all three strict reset gates.

Limitations: D-129 save acknowledgement is not persisted server-side (no schema; the contract has no acknowledge route). Guidance is the home prompt while 0 codes remain, not a hard gate, to keep ordinary login unchanged. The notice text mentions "company administration", which is generic but imperfect for the Owner. Timing between known and unknown request codes is not constant; the throttles bound it.

## Claude A closing delta (2026-10-17, uncommitted)

Correction: the acknowledgement limitation above was wrong. Existing audit_events can hold it without schema, and it is now implemented as follows.

1. Acknowledgement without schema: `POST /owner/recovery-codes/confirm` (`owner.recovery-codes.confirm`, under EnsureOwnerSession, CSRF, private headers) goes to `OwnerRecoveryCodesController::confirm`.
   - Inputs: only `saved === '1'` and `set_version` matching `[1-9][0-9]{0,8}`.
   - `OwnerRecoveryCodes::acknowledge(Session, int setVersion)` rechecks inside `transactionAsCurrent`, with the user lock first and the newest-version read locked.
   - It rejects an unknown or stale version and a newest set with no unused codes, as a generic 422 with the count only. A stale session redirects to login.
   - It writes a `user.recovery_codes_saved` audit holding only `{set_version, codes}`, at most once per set version (a duplicate is a no-op), then redirects to `owner.sessions` with `codes_saved`.
   - GET never acknowledges. No login factor, activation change or hard gate.
   - The reflection test now pins all public signatures, typed, and forbids any user-ID parameter.
2. Tests added to existing suites, so CI filters are unchanged:
   - `OwnerRecoveryCodesHttpTest` (now on StaffSetupTestCase): the issuing response's confirm form has only `_token`, `saved` and `set_version` and no raw codes; GET does not acknowledge; 8 malformed or stale inputs are rejected; a repeat is audited once; a version made stale by rotation is rejected; a fully spent set is rejected; a stale session goes to login; anonymous and staff sessions cannot confirm.
   - `PasswordRecoveryGuardTest`: route contract, disabled guard and CSRF cases for the confirm route.
3. `OwnerPasswordResetTest`:
   - Rollback proof: a failure injected at the notice insert, after the link, code, password, session and audit writes, restores the full snapshot, and the same link and code then succeed.
   - Latest-set proof: a directly inserted newer set leaves the older set unused and unrevoked; the older code is rejected and a newer code is accepted.
   - The blocked-consumer test is renamed `test_code_revocation_committed_while_a_consumer_waits_fails_closed`. It proves that revocation committed during the lock wait fails closed. It is not a real concurrent issuance.
4. New key used but not defined: `password_recovery.codes_saved_rejected` (Codex owns lang).

Local results: full suite 1261 tests, 468 passed, 793 skipped (no MariaDB here), 0 failed. Pint and `git diff --check` pass. All DB-backed assertions, including every acknowledgement, rollback and latest-set test, remain unexecuted until Codex runs the strict MariaDB CI.
