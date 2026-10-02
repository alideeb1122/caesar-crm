# S-01-D4-LANG — release translation completeness

Registered before code; Codex implements/tests, Claude independently reviews.
Base: merged AUTH8b-3 main0d86973086a4c1a0ccde82629ecfca0b8784c03a.
Branch: feature/s01-release-translations.

Claude D4 refresh found ReleaseBuilder and ReleaseBundle omit lang/. This small
correction precedes building any current-main bundle. It does not authorize
protocol3, deployment, document-root switching, migrations, accounts or secrets.

Paths: tools/deploy/{ReleaseBuilder,ReleaseBundle}.php;
tests/Feature/{ReleaseBuilder,ReleaseBundle}Test.php; this card;
PROJECT_STATE, TASK_BOARD, CHANGELOG, VERIFICATION, S01_D4_REVIEW.md.
Acceptance: AR/EN translation bytes survive production build and extraction;
nested lang secrets remain refused before extraction; existing path/runtime/
dependency guards preserved; local tests/Pint/diff, CI and Claude immutable-head
review before merge. No live mutation and no expansion of the SSH key.

D4 protocol3 plan is proposed only and needs refinement: do not bundle schema
migration into automatic activation without a separately verified backup and
database scope, do not silently switch document root or assume web-readable
storage when directories are0700. Live first account still needs trusted
cPanel entry and SMTP/Owner inputs entered there, never secret values in chat.

Claude accepted immutable6e41b968e7b782f78564da140196b90b34b4cd3c with no must-fix.
Codex independently diff-checked: only two production lines add lang roots;
all changed paths registered. Local full suite642 total/246 passed/396 skips/
1068 assertions; deploy-focused51/49 passed/2 Linux skips/188 assertions.
CI required to prove Linux tests and production bundle; PR29 attached.
User confirmed availability for the trusted cPanel first-install command; no
automatic unrestricted key authorization or secret sharing is implied.

All eight checks at6e41b96 passed. Linux PHP8.4 quality gate ran the full suite:
273 passed/369 DB skips/1211 assertions (no platform skip); production bundle
build succeeded on push and PR. MariaDB push37065486806/PR37065533013 each
442/6333 before and after full reset without skips. Final docs CI before merge.
Owner also explicitly approved staging-only current/public document-root
switch preserving old public and requiring SSL/rollback checks; implementation
of activation remains separate, and the SSH key stays upload-only.
