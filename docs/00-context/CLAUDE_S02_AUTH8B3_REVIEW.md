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

Status: planning only. No runtime code or staging changed by this card.

Required integration correction from PR27 review I2: authenticated GET and
POST /login must redirect to /owner before OwnerLogin::start can discard an
existing full session. No invisible abandoned device slot or silent replacement.
Stale/expired proofs may restart login; temporary attempt locks alone do not
discard an existing valid session (D-234).
