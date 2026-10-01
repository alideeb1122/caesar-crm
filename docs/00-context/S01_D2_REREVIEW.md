# S-01-D2 targeted delta review (read-only)

Same boundaries: read only, no shell/writes/stage/commit/push/deploy. Review
only the delta in BootstrapInstaller.php, build-bootstrap.php and the single
removed assertion in StagingBootstrapTest.php. Previous session reviewed the
full files. No server installation has taken place.

- O1: fsync after fflush for every newly written installation/backup/temp file.
- O2: non-CLI payload now uses php://stderr diagnostic, then exits.
- O3: builder prints gate and full command SHA256.
- O4: explicit false check for missing canonical home, no TypeError.
- O5: refuse heredoc delimiter collision.
- O6: removed irrelevant temp-home no-write assertion for fixed production
  target refusal test; actual stdin exit78/error-output assertions retained.

R1/R2 remain mandatory before command handoff: isolated committed snapshot
on feature branch, Linux CI including both skipped Unix tests, generated
command built from that clean committed tooling with hashes recorded.
They will be performed by Codex after this source re-review, no merge needed.

Codex evidence for prior snapshot: 27 passed / 94 assertions, two Windows-only
skips. The revised snapshot is being rerun. Confirm no new code blockers;
do not claim R1/R2 completed or live SSH safe. Session source review only.
