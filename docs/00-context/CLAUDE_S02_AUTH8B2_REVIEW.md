# AUTH8b-2 — Owner login and session services

2026-10-02. Code accepted by Claude at 5866bcd in PR27, not merged yet. Base main 147af3390fdd6c3d000157d77de8c338d9815433 after reviewed AUTH8b-1 PR #26 merge. Branch feature/s02-owner-login. Claude plans/reviews; Codex implements/tests/docs. Owner authorizes completing local login and later reviewed Staging trial, not a partial bypass or current live account. Planning statements below are historical.

Scope selected by Claude: integrated ordinary active Owner password/TOTP login and session issuance, not an unused proof-only service. No HTTP, views, routes, middleware, config, migrations, bootstrap/SMTP unlocking, live account or deployment. AUTH8b-1 activates only; pending services stay pending-only. Claude confirmed final system lock-onset actor correction and narrowed runtime API. Owner approved the remaining clarification in D-234; no policy blocker remains.

Registered proposed paths: new app/Identity/LoginDevice.php, TotpVerification.php, OwnerLogin.php, OwnerSessions.php; existing FirstOwnerCredentials.php and FirstOwnerTotp.php; new tests/Unit/LoginDeviceTest.php, tests/Feature/OwnerLoginTest.php, OwnerSessionsTest.php; existing FirstOwnerCredentialsTest.php, FirstOwnerTotpTest.php, FirstOwnerOnboardingTest.php and FirstOwnerOnboardingHttpTest.php for new audit assertions/cleanup; .github/workflows/mariadb-contract.yml test filters only; lang/ar/login.php and lang/en/login.php if service-specific errors require keys; this card, PROJECT_STATE, TASK_BOARD, CHANGELOG, VERIFICATION and data-model/01-identity-organization-access.md for hash/event notes. No existing activation or schema changes.

Claude refined plan, with final targeted corrections confirmed:

- Final readonly LoginDevice groups four present-day metadata inputs instead of seven complete() arguments: sensitive lowercase 64-hex random device key, trimmed UTF-8 device_name 1..100 and user_agent_summary 1..255 without controls, validated/normalised IPv4/IPv6 <=45 bytes. No factory/interface. Later HTTP passes actual peer IP without introducing proxy trust.
- Shared concrete TotpVerification serves enrollment and login, preserving +/-1 thirty-second step, newer-step replay protection, five wrong codes / fifteen-minute lock, corrupt-secret failure without counting a wrong code, and committed counters before validation rejection. FirstOwnerTotp refactor preserves behavior apart from approved lock-onset audit. FirstOwnerCredentials keeps pending verify(), adds active verification and shares the counter transaction/timing protection instead of duplication.
- OwnerLogin start(Session, accountCode, password) produces only server-side TOTP-stage proof bound to session/id/deadline/security fingerprint, 300s after successful password check. complete(Session, code, LoginDevice) locks user then credential, rechecks active system Owner/bootstrap/permanent password/verified email/confirmed acknowledged non-disabled TOTP, user and TOTP login locks, proof expiry and fingerprint after waits. Successful OTP replay-state update and session issuance/audit are atomic; errors roll back all three. No full permission from a password proof.
- Purpose-separated HMAC-SHA256 hashes for random session token and device key; raw token lives only in server-side Laravel session. Session timestamps: DB UTC DATETIME(6), absolute 43200s, idle 3600s capped at absolute. Audit login success only after real issuance, never merely password/OTP success at session cap.
- OwnerSessions stored server-side payload owner_session: user_session_id, raw token, absolute deadline and HMAC security stamp computed after session regeneration, not before. Fingerprint includes current owner/password/status/role/department/email/bootstrap and TOTP credential id/ciphertext/confirmed/disabled/set-version/ack state. Excludes counters, locked_until, updated_at and last_used_timestep so normal verification is not credential invalidation. Copied payloads and stale fingerprints cannot grant access. Service API includes issue/revoke/current/assertCurrent and restricted choices as actual stamp consumers; full D-038 list/revoke-all/logout stay later. No fictional schema fingerprint column or unused interface.
- Cap counts only unrevoked, unexpired rows under the user lock; never inserts a third session or silently evicts. At cap, commit consumed OTP and reset OTP failure state, but no session or login-success event. Issue separate choice-stage proof, 300s from the locked cap decision. Choices expose only session id/name/device summary/last activity, never IP, login time or hashes. Choice proof permits own-session explicit revocation plus audit only, then must restart password and fresh TOTP login. Stages cannot substitute for each other or grant privileged access.
- D-232 already authorizes lock-onset auditing for pending/enrollment and active login; no new owner approval for auditing. Record only newly reached five-failure locks, not each bad attempt. Claude confirmed system/origin lock events user.password_locked/user.totp_locked: subject user, anonymous actor trio NULL, safe locked:false/true JSON and result=failure. Do not attribute an unauthenticated failure to the account owner. Real authenticated success/revocation stores role/department snapshot under lock.
- New audit rows require cleanup before users in existing Credentials/Totp/Onboarding/OnboardingHttp test teardown and exact safe-event assertions. Activation already cleans audit/sessions; Password/EmailDelivery direct fixture locks do not create audit rows. CI both full and reset filters run new tests with fail-on-skipped.

Acceptance: real isolated MariaDB, password/OTP locks and no repeated onset audits; incomplete/pending/suspended/terminated/wrong-role/bootstrap users refused, OTP window/replay and corrupt secret, proof/stage expiry at 299/300s and during lock waits, swapped/stale proofs/security stamps, hash and metadata secrecy, post-regeneration valid stamp. Exact cap side effects and choice safe-key allowlist/ownership/expiry; concurrent completions for second slot; rollback of session/audit/timestep or failure-counter/audit under injected persistence errors. Validated LoginDevice boundary providers. Retain all accepted activation/enrollment regression tests. No local skips presented as DB proof, and Claude immutable-head review plus final-head checks before merge.

Remaining after service slice: reviewed login/OTP/choice HTTP, device cookie year/encrypted/HttpOnly, current-session middleware and read-only idle status; protected Owner landing and D-038 own-session full list/revoke-one/revoke-all/logout, warning/stay-active behavior. Placement of remember-account-code and recovery-code consumption must be recorded against existing requirements before claiming complete login. Then separate Staging release card with environment/key/mail/bootstrap/backup/rollback checks; never claim current code is deployed.

Owner clarification closed: D-234 is the single source for temporary bad-attempt locks versus existing sessions. No policy question remains. Plan ready for implementation; login-service code not started yet. Actual credential/role/department/status/TOTP changes retain existing security invalidation requirements.

This approval-recording update adds docs/00-context/DECISIONS.md to allowed documentation paths for D-234 only; no other policy change.

Implementation test-support path: tests/Support/ActiveOwnerTestCase.php holds the
real activated-Owner fixture used by both new login/session test classes. This
is shared setup, not a fake database or alternate production identity path.
Owner selected complete real login before staging on 2026-10-02; implementation
is in progress, not accepted or deployed.

Implementation reference: four concrete services implemented, with shared real
fixture and new unit/DB tests. Local PHPUnit at 648e80a passed 589 tests (220 passed,
369 MariaDB/platform skips), 957 assertions. Both real MariaDB runs failed the
second-slot concurrency assertion after full reset: two sessions were issued
instead of one. This is a blocking defect, not an accepted flaky test. No HTTP/live gates
changed. Review includes the D-234 approval recording and historical D4 planning
record (docs/00-context/S01_D4_REVIEW.md) only; D4 has no production code here.
Compare production/test changes against main 147af3390fdd6c3d000157d77de8c338d9815433.

Review corrections: B1 adds exact enrollment TOTP onset-audit assertions; I1
uses SELECT id FOR UPDATE for the cap and locking reads for transactional
choice/current-session checks, rather than repeatable-read snapshots. Existing
two-process concurrency assertion is unchanged. I3 adds exact counter reset
and choice refusal for expired proof/revoked/expired own targets. I4 documents
hash purposes and events; I5 marks old status records historical.
I2 is handled by an explicit AUTH8b-3 requirement: both GET and POST login
must redirect a currently authenticated session to /owner before start() can
invalidate it. No service logout or authenticated session is silently replaced.
Claude accepted immutable code head 5866bcd, B1/I1-I5 closed. All eight checks
green: MariaDB push37060213678 and PR37060221943 each passed 394 tests/5758
assertions before and after full reset with no skips, retaining strict two-process
concurrency. Local592 total/220 passed/372 skipped/957 assertions; Pint and
diff-check passed. Final documentation head still requires checks before merge.
