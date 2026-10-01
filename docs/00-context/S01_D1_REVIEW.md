# S-01-D1 review brief

Read-only review of the new probe-only SSH gate. Read AGENTS.md and this brief,
then only `tools/deploy/staging-gate.php`, `tools/deploy/README.md`,
`tests/Feature/StagingGateTest.php`, and phpunit.xml as needed.

Scope: first step of approved S-01 staging preparation. User requests automatic
application uploads, never manual uploads. This increment installs nothing;
bootstrap/authorization, uploader, atomic deployment, rollback are subsequent
increments. Never modify legacy systems, Production, database, or credentials.
Never write, stage, commit, push, deploy or start another session.

Working-tree review base: merged foundation `origin/main@3bf6499`; three named
new files are untracked. Existing dirty planning documents belong to separate
approved work and must remain untouched. Review the complete named files, not
unrelated planning diffs. This is a pre-install review, not merge approval.

Acceptance: exact allowlist command `crm-staging-probe`; reject interactive
shell, arbitrary commands, extra arguments, shell injection, scp/sftp/rsync;
never echo attacker input, execute it, write files, read secrets, boot Laravel
or access a database. Return truthful PHP/extension status with nonzero failure.
Forced command + restrict installation is NOT implemented/verified yet and
cannot be claimed safe from this source review alone. Same OS account is not
full filesystem isolation. CLI infrastructure is intentionally outside Laravel,
not a raw PHP application page.

Codex evidence: PHPunit gate slice passes 11 tests / 36 assertions; Pint passes.
Commands: `C:\php\php.exe vendor/bin/phpunit --filter StagingGateTest`,
`C:\php\php.exe vendor/bin/pint --test`.
No live SSH, HTTP, installer, MariaDB or rollback verification.

Report only actionable file/line findings and optional suggestions separately;
state whether this probe-only increment can proceed to bootstrap design and
explicitly list unverified boundaries. Do not claim to have run tests.

## Review outcome — 2026-09-29

Claude session `e65b42ab-5d47-45e3-8a19-69969e2ede6e` completed read-only review
and targeted re-review. F-1 (non-CLI STDERR crash) and F-2 (CLI versus HTTP
readiness scope) fixed by Codex and accepted; no new blockers for proceeding to
bootstrap design. This is not installation or merge approval. Both relay runs
reported no Git-visible read-only violation.

Codex reran full PHPUnit: 19 tests / 64 assertions; Pint and diff-check pass.
The deficient-runtime test uses the currently installed shared pdo_mysql build;
if a future PHP distribution compiles it statically, revisit that fixture.
The ea-php84 path was already observed working in the authenticated cPanel
terminal during hosting discovery, but bootstrap must recheck it before use.
Non-CLI denial under real web SAPI, live key restrictions, client host pinning,
bootstrap, HTTP, MariaDB, uploads, atomic activation and rollback remain untested.

Full local review artifacts:
`C:/Users/DELL/AppData/Local/Temp/caesar-s01-d1-review-20260929/final.txt` and
`C:/Users/DELL/AppData/Local/Temp/caesar-s01-d1-rereview-20260929/final.txt`.
