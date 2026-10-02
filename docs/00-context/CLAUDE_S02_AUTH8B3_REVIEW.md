# AUTH8b-3 — HTTP and protected Owner runtime planning

Owner requested complete usable login, then staging, without preview-only
substitution. Claude plans/reviews; Codex implements/tests. AUTH8b-2 PR27 is
under immutable-head review and real MariaDB CI, not merged yet.

Current planning scope: this card, PROJECT_STATE and TASK_BOARD only.
Record exact implementation paths before any code changes. No live account,
SMTP/CLI bootstrap unlock or deployment during planning.

## Required result

Integrate existing pending-only onboarding and FirstOwnerActivation with the
reviewed active Owner login/session services into an understandable HTTP flow.
Password-only proof must not reach Owner pages. Preserve agreed 900s onboarding,
300s ordinary login/choice, device cap2, 3600s idle and 43200s absolute lifetime.
After confirmed TOTP and acknowledged recovery codes, explicit activation
leads to ordinary login, never grants privilege from the old onboarding proof.

Protect Owner landing with current user/credential/session security state, real
identity, mobile hamburger and clear unavailable department actions; no invented
records, no attendance or chat bubble. Reuse accepted visual assets/components
without turning the loopback-only preview into a public fallback.

Provide own session list, revoke-one/all and logout with approved auditing,
idle warning/stay-active and read-only status that does not extend idle time.
Use the year-long encrypted HttpOnly random browser identifier (D-233); secure
on HTTPS and no account identity/privilege in it. Remember account code only.
Confirm exact recovery-code consumption placement against existing requirements:
single-use hashed current set, no weaker unrestricted identity shortcut, no
silent reset of TOTP or bypass of verified password/security locks.

HTTP must not flash passwords, OTP, recovery codes or raw session tokens; use
CSRF, no-store and no-referrer on authentication/private responses and errors.
Define strict local/testing access and later explicitly enabled HTTPS staging
access without APP_ENV=local tricks, trusting forwarded IP headers, or changing
live readiness flags. No new policy questions unless actual ambiguity affects
security/business rules. Keep this one integrated runtime slice if maintainable;
if splitting is essential identify only the minimum meaningful sub-slices.

## Evidence

CLAUDE_S02_AUTH8B2_REVIEW.md; app/Identity/OwnerLogin.php and OwnerSessions.php;
FirstOwnerOnboarding.php, FirstOwnerActivation.php, FirstOwnerActivationProgress.php,
FirstOwnerTotp.php and FirstOwnerEmailVerification.php; routes/web.php;
FirstOwnerOnboardingController.php; EnsureLocalOnboarding.php; bootstrap/app.php;
config/session.php and onboarding.php; resources/views/identity/onboarding/*;
resources/views/owner/* and public/css/owner-preview.css, public/js/owner-navigation.js;
DECISIONS D-038/D-182/D-231/D-232/D-233/D-234, and identity data-model recovery rules.

Acceptance plan must cover HTTP real MariaDB/browser paths, pending/active and
replay/expired/capped/revoked/locked states, secret/cookie guards, concurrent
touch/revoke, stale account/session state, responsive visual verification and
all previous local onboarding/preview security regressions.

Status: final refined plan accepted by Claude after correcting staging activation
and recovery reuse. PR27 merged at main625f27211e1a29674aee4053af04860cb9eae972.
Codex implements on feature/s02-owner-http; no live account, flags or deployment.

Registered implementation paths:
- app/Identity/OwnerLogin.php, OwnerSessions.php (no RecoveryCodes abstraction).
- app/Http/Controllers/OwnerLoginController.php, OwnerController.php (new);
  FirstOwnerOnboardingController.php (activation only).
- app/Http/Middleware/EnsureIdentityHttp.php (new shared guard),
  EnsureLocalOnboarding.php (delegate existing wrapper), EnsureOwnerSession.php (new).
- bootstrap/app.php, routes/web.php, config/onboarding.php.
- resources/views/identity/owner-login/{layout,login,second-factor,choice}.blade.php;
  identity/onboarding/{layout,step}.blade.php;
  owner/{layout,home,sessions,preview}.blade.php and owner/partials/navigation.blade.php.
- public/js/owner-session.js; public/css/owner-preview.css and onboarding.css
  (runtime controls only); lang/{ar,en}/{login,owner,onboarding}.php.
- tests/Feature/OwnerLoginHttpTest.php, OwnerSessionHttpTest.php,
  OwnerHttpGuardTest.php, RecoveryCodeLoginTest.php (new); existing
  OwnerLoginTest.php, OwnerSessionsTest.php, FirstOwnerOnboardingHttpTest.php,
  FirstOwnerOnboardingHttpBoundaryTest.php, OwnerPreviewTest.php;
  tests/Support/ActiveOwnerTestCase.php; .github/workflows/mariadb-contract.yml filters.
- this card, PROJECT_STATE, TASK_BOARD, CHANGELOG, VERIFICATION,
  docs/02-architecture/data-model/01-identity-organization-access.md.

Final invariants: one fail-closed pre-session guard covers all identity routes,
local loopback existing flag or strict opt-in HTTPS staging host/APP_URL/file
Secure/HttpOnly/same-site/host-only cookies; production unregistered; preview
remains local/testing only. Staging onboarding notice and explicit activation
redirect to ordinary login, no privilege inherited from pending proof.
Recovery factor is consumed at cap too, locks user/TOTP/code and shares counters;
no replay, no recovery code reset/disable or emergency bypass. Warn before submit.
Proof deadlines all use Date provider; DB UTC remains for OTP/persisted sessions.
Remember boolean participates in HMAC; only after real auth set encrypted
account-code cookie for one year; device random cookie never stored in proof.
challenge GET uses locked identity without writes. Session list/status/touch/
revokeOwn/revokeAll/logout share user/TOTP/session current locking prologue.
Touch uses one DB timestamp and never interprets unchanged affected-row count
as expiry; only real page GET or explicit stay POST touch. RevokeAll includes
current; revokeOwn rejects current (explicit logout); expired rows not rewritten.
Runtime partial receives overviewUrl, preserves mobile hamburger, no fake data.
Raw token intentionally in server session only; never response/flash/log/client.
No PW/OTP/recovery secret/device key in session storage. No optional audit factor.

Acceptance: all original service/onboarding/preview regressions plus true
HTTP activation/login/pending isolation, cap/choice/recovery replay+race,
same-timestamp touch/revoke, idle/absolute/status read-only, exact audit and
cookie/CSRF/no-store/error/metadata guards. Real MariaDB before/after reset,
Claude immutable code review, AR/EN desktop/mobile browser verification.

Implemented candidate: activation POST, active login/TOTP/recovery/choice,
protected Owner home and sessions, explicit logout/revoke-all, read-only status
and stay-active, shared opt-in staging guard (not enabled), encrypted random
device and remember-code cookies. Local PHPUnit636 total/243 passed/393
MariaDB/platform skips/1042 assertions, Pint/diff and Blade compilation passed.
These skips are not DB or browser proof. Real MariaDB CI and Claude review
pending. Live bootstrap/email readiness remains unchanged; no account/deploy.
No runtime browser verification yet. Existing preview source retained; partial
overview URL is explicit for preview versus runtime.

Required integration correction from PR27 review I2: authenticated GET and
POST /login must redirect to /owner before OwnerLogin::start can discard an
existing full session. No invisible abandoned device slot or silent replacement.
Stale/expired proofs may restart login; temporary attempt locks alone do not
discard an existing valid session (D-234).

Claude first code review requested I1-I3: preserve full authentication on every
login subroute (browser Back included), add a positive strict-staging cookie
case, and exercise HTTP recovery/cap-choice plus activation-to-ordinary-login.
These corrections are implemented with regression tests. I4 stale-other-session
revoke now returns to the sessions page so the validation message is visible.
MariaDB initially exposed pending-proof loss when unauthenticated /owner was
visited before TOTP; bd61f78 denies access without deleting that pending proof.
That head passed all eight CI checks. New corrections need immutable re-review
and their own CI. Local suite: 640 total, 244 passed, 396 DB/platform skips,
1058 assertions; Pint and diff checks passed. No local DB proof is claimed.
Optional onboarding navigation and last-five-minute absolute-expiry UX remain
nonblocking observations, not new bypasses or scope expansion.

Final code acceptance: Claude accepted immutable a6c7b269c7399df346b8c23d7b393ca4de60d23c
and confirmed I1-I4 and bd61 pending-proof preservation, no must-fix findings.
All eight checks passed on that head. MariaDB10.11 push37064203064 and
PR37064209741 each passed 442 tests/6333 assertions before and after full reset
with no skips. Optional N1: stale-other revoke wording can be improved with a
dedicated message/test; N2: add direct revoked_at assertion to cap HTTP case.
Neither blocks accepted code. Local browser AR/EN login/protection checked,
360/768/1280 no horizontal overflow; not a full authenticated-browser trial.
No local MariaDB exists; real DB/HTTP continuation proof is CI, not preview.
Final documentation head must pass CI before merge; no live account or flags.
