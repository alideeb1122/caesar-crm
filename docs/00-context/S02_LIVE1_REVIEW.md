# S-02-LIVE1 — Owner staging operation

Explicit user request: run the real Owner on staging, then the user creates
their account. Not a public demo or bypass of email/TOTP/session controls.
Codex implements; Claude plans and reviews. Planning only at this checkpoint.
Allowed planning paths: this card, PROJECT_STATE, TASK_BOARD, VERIFICATION.

Current UI3 PR31 head 5bcc24c has eight successful checks and accepted Claude
code/docs reviews; merge is authorized as part of the requested publication.
Installed ACT1 source f5081cc; domain current/public, private shared .env.
Last user-supplied db:show: dedicated MariaDB caesar_crm_staging, runtime
caesar_crm_stg, 0 tables. This is historical evidence, not a current remote read.
DB1 acceptance is conditional on runtime/migration user separation; implement
the approved separation rather than silently deferring it. Credentials remain
in the user's trusted cPanel terminal, never in chat/Git/logs.

Outstanding concrete operations:
1. Confirm separate migration user and restrict runtime privileges; backup
   dedicated schema privately, execute reviewed migrations, verify status.
2. Deploy reviewed UI/runtime code to a new release and preserve current for
   rollback. TrustedActivation is first-install-only and must not be rerun or
   have current removed to bypass its guard. No wider SSH key capability.
3. Review removal of hardcoded command readiness locks only after implemented
   activation/login gates and receiver checks are proven. No env unlock bypass.
4. User enters SMTP credentials privately; HTTPS/session settings verified.
5. Trusted interactive bootstrap, email worker, user completes real password,
   verification, TOTP/recovery confirmation, normal login and Owner pages.

User confirmed caesar_crm_migrate linked to caesar_crm_staging with ALL
PRIVILEGES; actual grants still need live inspection. SMTP supplied:
mail.caesar-road.com:465, authenticated implicit TLS, sender/login
it-department@caesar-road.com. No password supplied or requested.
PR31 merged to main14c9f5a; its four main checks passed. Pinned SSH probe now
returns protocol2/upload-only/ready/PHP8.4.26/no missing extensions. No server
files, schema, SMTP configuration or account changed by this planning card.
Acceptance: actual HTTPS Owner session and workspace navigation, no preview,
email/TOTP required, signed-out denial, database migration evidence, rollback
boundary kept separate from schema. No claim that section business features
are implemented.

## Claude planning handoff, 2026-10-03

DB1 can use installed f5081cc: migrations unchanged. Runtime requires only
SELECT/INSERT/UPDATE/DELETE, separate migration user supplies schema privilege.
Verify actual tools/config-cache/grants/empty dedicated database before backup
and migrations. Do not use SHOW GRANTS in screenshots: MariaDB may expose
authentication hashes. Diagnostic query returns privilege names only.

Next bounded code paths accepted in plan (not implemented):
- Upgrade: TrustedActivation.php, build-trusted-bootstrap.php, deploy README,
  TrustedActivationTest.php, TrustedActivationBootstrapTest.php. Shared checked
  release construction, distinct first-install/upgrade checks, current receipt
  and handler validation, reject residue/same commit, preserve old release,
  atomic next-link switch and separate code-only rollback. Existing shared.env
  remains private/unreplaced. Upgrade profile may accept smtp and identity-on,
  retaining HTTPS/session/security invariants; first-install profile unchanged.
- Readiness: BootstrapFirstOwner.php, DeliverFirstOwnerEmail.php, stale delivery
  comment and existing command tests. Remove hard locks only after reviewed
  activation/login evidence, retain trusted TTY, one-time bootstrap, exact DB
  confirmation, SMTP/origin fail-closed behavior and mandatory email/TOTP.
No runtime policy was changed by the plan. Each code slice needs fixed-commit
Claude review and CI before upload/operation.

Codex correction to planning claims: local empty bootstrap/cache does not prove
live config-cache absence; inspect it before migration overrides. Do not send
arbitrary rollback command, run first-install again or delete current. SMTP
credentials remain user-only; mail configuration and secret entry are pending.

DB1 read-only diagnostic reviewed by Claude: passwords prompted, no SHOW GRANTS
or hashes; M1 schema-grant escaping corrected via CHAR(92) normalization and
grant schema name shown. Global runtime grants are shown too. Bash syntax
validated locally; no live diagnostic execution yet. User must restrict runtime
to SELECT/INSERT/UPDATE/DELETE in cPanel and share non-secret diagnostic output
before backup/migrations. External command artifact:
C:/Users/DELL/Documents/Codex/2026-09-09/new-chat/artifacts/owner-live1/01-database-check.sh.
Claude's targeted re-review closed M1 with no remaining must-fix. Empty grant
output is inconclusive, not proof of no privileges; inspect safely before any
migration. Never share unredacted SHOW GRANTS/authentication hashes.
