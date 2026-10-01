# S-01-D2 — bounded read-only pre-install review

## Task, authority and scope

Review bootstrap that installs the existing probe-only SSH gate and authorizes
one dedicated public key under forced command + restrict. The owner explicitly
requested this setup with no manual application uploads. Follow AGENTS.md:
Codex implements, Claude reviews; preserve existing apps/Production/DBs and
unrelated dirty planning work. No edits, staging, commits, pushes, shell tools,
credentials, server access or delegation. Report source evidence only.

Predecessor: `S01_D1_REVIEW.md`, accepted F1/F2, and S-01 acceptance criteria.
Commands limited to probe-only now; full deploy, atomic releases, rollback,
MariaDB and GitHub deployment workflow deliberately out of this increment.

## Review set

- `tools/deploy/BootstrapInstaller.php`
- `tools/deploy/build-bootstrap.php`
- `tools/deploy/README.md`
- `tests/Feature/StagingBootstrapTest.php`
- Existing gate as context, and AGENTS.md if needed.

Base `origin/main@3bf6499`; branch `fix/s01-claude-review`; these four named
implementation files are untracked working-tree changes. The review snapshot
is frozen during your run; unrelated dirty docs must not be reviewed as D2.
No commit/PR exists for D2 yet. This is pre-install review, not merge approval.

## Acceptance and external effects

Generator creates paste-once trusted PHP heredoc, public key only, no network,
eval or private material. Production target fixed /home/caesar, ea-php84 and
non-root Linux account matching home owner. Install gate outside webroot and
restricted key entry, retain all other keys and backup exact original data;
refuse symlinks/hardlinks/wrong ownership/unsafe modes/conflicting existing
gate or same-key authorization. Repeat without duplicates. Atomic keys rename
after conflict recheck; lock covers own installer instances only. No broad
recovery overwrite. Shared caesar UID is not OS isolation against other apps.

## Tests executed by Codex

- Full PHPUnit: 29 cases, 27 passed, 2 explicitly skipped on Windows, 94 assertions.
- Skips: Unix symlink and mode checks (available as Linux CI tests but not run
  there yet); WSL absent. No claim of actual Linux permissions verification.
- Real filesystem preservation/backup/idempotence/conflict/hardlink scenarios.
- Generator's resulting PHP linted and run over stdin to test the actual
  heredoc execution path refusing the wrong host; STD* constants unavailable
  in PHP stdin execution handled via php://stderr.
- Pint formatted; diff-check passes. Tests use filesystem/child processes,
  no mocks and no weakened existing tests.
- Server interpreter observed ea-php84 8.4.25 in authenticated cPanel terminal
  during discovery, but installer rechecks it. No live bootstrap or SSH yet.

## Review request

Find blockers before handing generated command to owner for authenticated
cPanel execution. Focus on accidental damage, bypass of key restrictions,
failure ordering, key preservation, runtime validity, symlinks, generated
payload correctness and simple maintainable design. State required fixes,
optional improvements and remaining runtime checks distinctly. Do not claim
you ran tests. Do not recommend weakening strict host checking or using
unrestricted cPanel Authorize. This scope may use standalone PHP CLI tooling
but not raw PHP application pages.

## Source-review outcome — 2026-09-29

Claude session `ce9547e1-39f8-493c-abbf-ce7b0eed2459` found no code blockers.
Required process gates: run Unix tests on Linux CI (R1); commit reviewed
tooling and generate command with recorded hashes from that snapshot (R2).
Codex adopted O1 fsync, O2 stdin-safe diagnostics, O3 printed hashes, O4 clear
missing-home failure, O5 delimiter guard, O6 remove irrelevant assertion.
Claude accepted all six in targeted re-review, no blockers. Both relay runs
reported readOnlyViolation=false. No merge or live installation approved by
source review alone.

Local rerun after fixes: 27 passed, 2 Unix-only skips, 93 assertions, Pint
and diff-check clean. R1/R2 are the next Codex steps before command handoff.
Full artifacts outside repository:
`C:/Users/DELL/AppData/Local/Temp/caesar-s01-d2-review-20260929/final.txt` and
`C:/Users/DELL/AppData/Local/Temp/caesar-s01-d2-rereview-20260929/final.txt`.

Codex clarification: reviewer suggested rereading /etc/ssh host public key,
but that path was already inaccessible in the hosting jail. Authenticated
cPanel loopback ssh-keyscan versus external scan established the pinned
Ed25519 key previously; do not retry the inaccessible path or use blind trust.
