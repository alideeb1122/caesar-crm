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
