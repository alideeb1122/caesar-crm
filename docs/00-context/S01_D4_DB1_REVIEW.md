# S-01-D4-DB1 — first staging schema

Operational plan reviewed read-only by Claude; not executed.
Conditional acceptance: resolve the approved runtime/migration-user separation
before execution. Current runtime user was given all privileges by the owner.
cPanel supports multiple database users; S01_ACCEPTANCE_CRITERIA.md requires
separation where supported. Owner direction is pending: implement separation
now or explicitly approve a staging-only deferral. No deferral is inferred.
Local migration sources are identical between HEAD a1eb963 and origin/main
f5081cc (git diff returned no changes). Expected successful first migration:
13 migration records in batch 1 and 14 tables including migrations; account-code
sequence and owner-bootstrap guard rows are not an Owner account.
Codex prepares/verifies, Claude reviews; user runs trusted cPanel commands.
Registered paths: this card, PROJECT_STATE.md, TASK_BOARD.md, VERIFICATION.md.
No production-code changes, new authentication policy or SSH capability.

Live evidence 2026-10-03: ACT1 release source main f5081cc installed successfully
under current/public, staging domain updated to that directory. HTTPS `/`200
with Caesar CRM. `/up` first503 with no DB configuration, then200/statusok after
the user privately added MariaDB settings to shared/.env. No secrets collected.
phpMyAdmin screenshot shows caesar_crm_staging has no tables. Fresh deployed
artisan db:show confirms driver/connectionmariadb, MariaDB10.11.19,
databasecaesar_crm_staging, usercaesar_crm_stg, host127.0.0.1:3306, Tables0.

Proposed next step: trusted-terminal first migration against that dedicated
empty database only, preserve a new private metadata/schema dump beforehand.
Password prompted by dump client, not passed in command/history or chat.
Successful nonempty dump is a prerequisite; no migration on failed backup.
Use existing reviewed migrations, not fresh/reset/seed/drop/automatic rollback.
If migration fails, retain backup/partial state, inspect before retry.
Afterwards migration status and HTTPS health are verified. No Owner creation,
email delivery, identity-route flag or readiness constant unlock in DB1.

Acceptance: Claude accepts concrete operational command/options/order; exact
target remains the screenshot-confirmed app configuration, no other database
target; all pending migrations show Ran, health200. Existing main migrations
already passed independent review and MariaDB10.11 CI; this is live execution,
not a claim that the live schema already exists. Source is installed f5081cc.

DB-only backup and application-docroot rollback are separate boundaries; no
claim that returning old docroot undoes schema creation. Since the target is
empty, before.sql contains metadata/schema, not a populated data backup.
