# S-01-D1 targeted re-review

Read-only, no tools that write, no commit/push/deploy. Re-review F-1 and F-2
from your previous S-01-D1 review; same scope and boundaries remain.

- staging-gate.php now exits separately for non-CLI before using STDERR.
- README explicitly limits readiness to CLI and pins ea-php84 for bootstrap.
- Tests add trailing newline/tab/case denial and a real `PHP_BINARY -n` deficient
  interpreter asserting nonzero failure with missing pdo_mysql.
- Codex reran full PHPUnit: 19 tests / 64 assertions pass; Pint and diff-check pass.

Read only the three changed files, report whether F-1/F-2 are closed and any
new blockers. Do not claim live SSH or bootstrap safety: neither is implemented.
