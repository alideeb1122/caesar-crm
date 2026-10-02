# S-01-D4 — staging activation planning

Owner requested staging deployment on 2026-10-02. Claude plans read-only;
Codex implements and verifies after recording the accepted implementation scope.

## Verified now

- The pinned dedicated SSH key successfully ran `crm-staging-probe`:
  protocol 2, upload-only, ready true, PHP 8.4.26, no missing extensions.
- HTTPS GET on staging.crm.caesar-road.com serves a LiteSpeed directory index,
  not the Laravel application. HTTP 200 alone is not deployment proof.
- `tools/deploy/upload-gate.php` accepts only probe and bounded upload commands.
  It has no activation, shell, SFTP, or remote consumption command.
- `ConsumedInbox` is a private local-only API. Its reviewed contract requires
  a separately reviewed caller before installing or invoking it on the server.
- `routes/web.php` keeps onboarding and previews in local/testing; Owner preview
  additionally rejects public hosts. Do not set APP_ENV=local to bypass this.
- AUTH8b-2 is planned, not implemented. Existing merged code is not complete login.

## Requested planning result

Recommend the smallest maintainable staging release procedure, with exact paths,
tests and trusted one-time installation boundary. Preserve the restricted key;
do not propose unrestricted authorization or a generic remote shell. Separate
artifact upload, private preparation, activation and HTTP verification. Determine
what can run before auth completion without exposing an unfinished account flow.
No manual application-file upload; a one-time trusted gate installation is a
distinct boundary that must be explained if unavoidable.

Keep secrets outside Git and public files. No real account, SMTP unlocking,
existing-system database access, or preview-route exposure in this planning card.
Specify backup/rollback and refuse unknown existing filesystem/database state.
Avoid new generic infrastructure and do not combine auth implementation here.

## Evidence to inspect

AGENTS.md; tools/deploy/upload-gate.php; tools/deploy/ConsumedInbox.php;
tools/deploy/ReceivedBundlePreflight.php; tools/deploy/ReleaseBundle.php;
tools/deploy/ReleaseBuilder.php; tools/deploy/GateUpgrade.php;
tools/deploy/build-release.sh; docs/00-context/S01_D3F_REVIEW.md;
routes/web.php; config/session.php; bootstrap/app.php;
docs/00-context/CLAUDE_S02_AUTH8B2_REVIEW.md.

Status: planning requested; no new upload, activation or database mutation.

## Claude planning result and Codex checks

Claude returned a read-only plan: main can serve welcome and health in staging
without auth changes or migrations. It proposed a protocol-3 gate with bounded
prepare, activate and rollback commands, a release activation class, bootstrap
builder update and local client. This is a proposal, not implemented capability
or accepted code. The first installation still requires authenticated cPanel.

Codex independently confirmed remote main is
147af3390fdd6c3d000157d77de8c338d9815433 and live `/up` returns 404.
The CLI bootstrap and email-delivery constants remain false. Chrome inventory
and its targeted retry both failed with a request-header-policy error, so no
authenticated cPanel terminal was available through browser control.

Corrections to Claude's assumptions: the old inbox occupancy is NOT reverified
by the probe. Historical setup already records a dedicated staging database and
user; do not create duplicates or claim their live state is checked. The existing
document root is historically /home/caesar/caesar-crm-staging/public; verify it
before considering a switch. A new protocol/public-root layout and first-release
rollback need targeted refinement before implementation, not blind acceptance.

Owner direction needed: deploy only welcome/health now, or complete actual
Owner login before the live trial. No usable authenticated Owner dashboard can
be promised from the current merged code. Trusted cPanel access is also needed
for the one-time installation; no unrestricted key authorization is proposed.

2026-10-03 refresh supersedes the direction question: owner selected real login;
AUTH8b-3 is merged PR28/main0d86973. Claude found missing lang/ roots in builder
and extractor; S01_D4_TRANSLATIONS_REVIEW.md registers this isolated correction.
Proposed protocol3 activation/rollback and current/public root switch remain
unaccepted, not implemented. Automatic migration needs explicit dedicated DB
verification and backup, and web PHP ownership/mode and AutoSSL compatibility
must be resolved before choosing the first-install layout. Existing protocol2
cannot install itself or create the Owner. No current bundle/account/SMTP unlock
or live activation occurred. Inputs belong in trusted cPanel, not this chat.

ACT1 replaces the protocol3 proposal: see S01_D4_ACT1_REVIEW.md and D-235.
User approved trusted terminal and staging-only current/public with old public
preserved. Upload key remains protocol2; no gate upgrade. F0 screenshot confirms
CLIuid2062, old root/public0750 caesar:nobody, correct old inbox SHA/0600,
ea-php84 handler and absent shared.env. Do not request F0 again. New main838a
artifact verified locally (translations present), not uploaded. ACT1 refined
plan addresses handler preservation, static ancestor/ACME access and nested
lock/old-inbox parking; DB/readiness and live account are later checked steps.
