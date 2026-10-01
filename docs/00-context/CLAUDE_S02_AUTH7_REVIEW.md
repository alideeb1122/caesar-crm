# AUTH7: restricted First Owner HTTP activation wiring

## Accepted candidate — 2026-10-02

Claude reviewed production code and tests, then closed R1/R2/R3/T1 on 50344e1 and accepted e880cc9 without blockers. R1 corrects expired-key instructions; R2 proves cookie/file-backed session round trips; R3 asserts GET business reads perform no writes; T1 asserts malformed inputs issue no DB queries. Real CI exposed a test-only stale Redirector session after rebuilding stores; rebinding its store restores flash assertions without weakening cookie, file persistence, CSRF or secrecy checks. Production authentication code did not change for that fix.

MariaDB push run 36925908860 on e880cc9: 225 tests/4181 assertions before and after full reset, no skips; isolated TOTP rollback/recreate 33/371. All eight push/PR checks passed. Local full suite: 423 total, 207 passed, 216 skipped, 942 assertions; skips are not local MariaDB evidence. Pint/diff check passed. PR #23 is ready for final documentation-head checks then merge; do not infer merge or deployment from candidate acceptance.

Browser: AR login and EN token receiver fit 375px without horizontal overflow. Actual initial navigation and same-document hashchange both fill a public synthetic 64-hex token and remove the fragment; no form submitted or credential entered. Static test pins no network/storage API hooks and autocomplete off; it is not a runtime network capture. Desktop preview and mobile hamburger checks are in UI2. No actual device, screen reader, live SMTP, account creation or production deployment tested.

Full active login, D-038 device/idle/absolute session persistence and permissions remain separate. First-login bootstrap and live-delivery readiness remain false. These later gates must be accepted before opening activation; local preview is still stateless visual-only.

## Historical plan and candidate notes

User requests continuing TOTP and wiring. Codex implements; Claude plans/reviews. AUTH6b must be accepted first. Do not treat the local public preview as authenticated UI.

Base c54a153. Claude supplemental plan read AGENTS/COLLABORATION and approved helper/manual text/receiving-proof boundary; no new owner decision. Implementation candidate: boundary tests 19/70 pass locally; four HTTP MariaDB tests await CI. Full local suite prior to final extra boundary test: 418 total / 205 pass / 213 skip / 929 assertions, Pint passed. Review/real CI pending. No schema changes; existing MariaDB filter FirstOwnerOnboarding already includes both HTTP test classes, so no workflow change required. Invalid proof can clear server-side session on GET as security logout, never business DB write. Raw REMOTE_ADDR/Host gate runs before session middleware and returns a plain 404 even with debug enabled; forwarded headers cannot authorize it.

Proposed smallest next slice: HTTP login/start limited onboarding, change temporary password, request/consume verified email, explicit TOTP begin/confirm and protected reissue/acknowledgement. Server-side sessions; CSRF on writes; no raw credentials/secrets in flashed old input, sessions, logs, URL, caches or external QR. No GET mutations. Local disabled runtime gate until reviewed. Existing backend rules are authoritative; no session-deadline extensions.

Full active-account login/Owner permissions and D-038 device/idle/absolute lifetime/revocation require their own session persistence slice before opening bootstrap. Existing first-login ready gate remains false. No real SMTP/account/deployment/legacy writes.

Claude plan received: thin controller, local boundary/header middleware, bilingual direct-response secret/recovery views, POST-only writes with CSRF, fragment receiver, read-only TOTP status, domain step query. AUTH6b merged #22 at main c54a153; sequencing blocker closed. No owner policy change: manual setup key/otpauth text without external QR; a fresh valid onboarding proof in the receiving browser is required, not necessarily the original requesting browser (consume binds eligible owner, not browser ID).

Implementation paths: app/Http/Controllers/FirstOwnerOnboardingController.php; app/Http/Middleware/EnsureLocalOnboarding.php; app/Identity/FirstOwnerActivationProgress.php and read-only FirstOwnerTotp::status; routes/web.php; bootstrap/app.php; config/onboarding.php; identity/onboarding Blade views; public/css/onboarding.css; public/js/onboarding-email-token.js; lang/ar/en/onboarding.php; FirstOwnerOnboardingHttpTest and local-gate tests; MariaDB workflow filter; this card/task/state/change/verification references. No migrations, schema changes or live effects.

HTTP gate defaults false, local/testing and loopback host/IP only, debug-disabled and server-side session required. Preserve stateless preview separately. No Auth guard: configured User model is not implemented; no full login. Domain progress helper keeps table/phase decisions out of the controller without circular dependencies. Each service revalidates on POST.

Acceptance: malformed shapes reject before services; no secrets flashed, stored in session, sent in URLs/headers/external QR; direct 200 no-store response for once-only material; invalid/expired proof goes to login; every mutation requires CSRF even in PHPUnit (explicitly exercise middleware). Same approved backend policies, verified token via POST after fragment clearing, queued is not sent; final page setup complete/activation pending, no department access. Actual MariaDB tests, browser layout checks, Claude review and final-head CI before merge.
