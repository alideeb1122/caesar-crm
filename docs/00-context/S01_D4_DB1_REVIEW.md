# S-01-D4-DB1 — first staging schema

Live migration checkpoint: user screenshot8725dfe9 shows all 13 expected table
names on caesar_crm_staging, HEALTH_HTTP200 and MIGRATION_COMMAND_FINISHED.
The earlier expected count14 was Codex's counting error: 12 domain tables plus
migrations are13; the two initialization migrations create no extra tables.
The screenshot does not show the preceding migrate:status lines; do not claim
the 13 Ran rows were visually reviewed. No bootstrap/account or SMTP yet.

Correction checkpoint: the prior backup directory suffix below was transcribed
incorrectly from the screenshot and must not be reused as a canonical path.
The first migration paste failed at backup stat, before password/PHP/migrations.
User ls confirms one private DB1 backup directory exists. Corrected command
resolves only /home/caesar/.caesar-crm-db1-backup.???????? with a Bash array,
requires exactly one directory, then retains canonical-path/mode/owner and the
same SHA256 checks. No schema work has occurred; no backup deletion/recreation.
Claude accepted this narrow correction with no must-fix; Bash syntax passed.
Live execution remains pending; do not infer a successful migration from review.

Operational plan reviewed read-only by Claude; not executed.
Runtime separation verified by user terminal screenshot 2026-10-03:
caesar_crm_stg schema privileges are SELECT, INSERT, UPDATE, DELETE only.
Earlier diagnostic screenshot showed global USAGE and the dedicated database
with zero tables; config cache absent and mysql/mysqldump available. User
confirmed caesar_crm_migrate linked separately with schema privileges and
successful authentication. No deferral inferred. Private backup still required
before any migrations; no schema operation has happened yet.

User terminal evidence: BACKUP_OK received. Private directory
/home/caesar/.caesar-crm-db1-backup.CJJozulF has mode700, before.sql mode600,
1542 bytes, SHA256194fbe868ed69f38fc3e2dba790238483e376fa7fb1b9f97bbf4271d2c90856e.
No dump content or password was shared. This is an empty-schema backup, not a
populated application data backup. Exact 03-migrate-database.sh command is now
under Claude review; checks backup bytes/owner/modes, source receipt/config,
isolated migration credentials and zero tables before any schema creation.
Shell/PHP syntax checked locally; existing migrations unchanged from f5081cc.
Do not claim migrations executed until user supplies the live result.
Claude accepted the exact 03-migrate-database.sh with no must-fix after reading
the existing 13 migrations and config. Expected-host/source guards may stop on
a mismatch; inspect, never bypass or automatically retry. No schema dump exists
in database/schema, so migrate will not launch a mysql CLI with credentials.
Post-run evidence required: 13 Ran, 14 tables, runtime username, HEALTH_HTTP200.

Claude accepted exact private backup artifact 02-backup-database.sh read-only.
Codex adopted review improvements: pin /bin/mysqldump, no-defaults first,
utf8mb4, print private directory identity before dump, silently check completion
footer, and emit BACKUP_OK only after metadata/SHA checks. Bash syntax passes;
live execution/result pending. Password prompt via /dev/tty; no dump contents
or secrets displayed. A failed attempt stays preserved, never auto-deleted.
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
