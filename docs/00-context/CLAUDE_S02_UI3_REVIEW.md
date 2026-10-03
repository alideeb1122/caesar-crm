# S-02-UI3: Owner workspace, independent of business-data integration

Owner request 2026-10-03: finish the Owner interface and navigation now;
the owner will create the real account when live onboarding is ready.
Codex implements/tests; Claude plans and reviews read-only.
Base a1eb963 (same application content as merged main f5081cc).
Branch feature/s02-owner-workspace. DB1 operational notes remain pending,
preserved unchanged; no migrations, secrets, account creation or gate unlock.

Sources: UX_WIREFRAMES.md WF-09/WF-12, UX_DESIGN_BRIEF.md, D-034,
D-037, D-095/107/112, existing UI1/UI2 and AUTH8b-3.
Existing PRODUCT.md is older guidance: latest approved system-font styling
and mobile hamburger take precedence. No Cairo, decorative gold or new theme.

Proposed implementation paths: routes/web.php (allowlisted GET only),
app/Http/Controllers/OwnerController.php (reuse existing guarded page flow),
config/owner_workspace.php (presentation-only page definitions),
resources/views/owner/**, lang/ar/owner_workspace.php,
lang/en/owner_workspace.php, public/css/owner-preview.css,
tests/Feature/OwnerPreviewTest.php, tests/Feature/OwnerWorkspaceTest.php,
tests/Feature/OwnerSessionHttpTest.php, this review card and
PROJECT_STATE/TASK_BOARD/CHANGELOG/VERIFICATION.

Acceptance: complete executive overview in the approved order with per-currency
financial placeholders, alerts, activity and reports, shared by preview and
authenticated runtime. All current Owner navigation destinations open explicit
read-only unconnected workspace pages (visa, reservations, transport, HR,
reports, employees, announcements, assignments, files, audit, administrative
conversation access, notifications, settings). No fake data, zero counts,
successful saves/exports, conversation messages or financial retry controls.
Conversations stay a description of the future audited access flow, not access.
Allowlist page keys, translated headings/descriptions and selected navigation.
Keep existing authenticated sessions real and separate; preview never calls DB
or session, exists only on local/testing loopback and never staging/production.
Preview loading/failure/denied are explicitly examples; runtime only honest
unconnected state. No fake loading timer. Mobile native hamburger, touch/focus,
RTL/LTR and 320px layout without horizontal overflow. No architecture layers
beyond flat presentation definitions and shared Blade partials.

Plan review accepted with fixes for route-parameter language links, selected
navigation, explicit runtime empty state, complete shared executive content.
Static period text is chosen with an unavailable explanation, not a fake filter.
Clarification under review: local stateless preview must let the owner browse
workspace pages before creating the live account, using existing preview GET
with an allowlisted page query; no public preview or fake authentication.
Add lang/ar/owner.php and lang/en/owner.php only to remove unused overview copy.
Add .github/workflows/mariadb-contract.yml only to include OwnerWorkspaceTest
in both existing real-MariaDB test filters; no infrastructure change.
Add tests/Feature/OwnerHttpGuardTest.php only to cover the new guarded URL
when identity HTTP is disabled, before database/session access.

Claude accepted the clarification: local preview page keys are strictly
allowlisted, including scalar validation; sessions excluded; language/example
links preserve page. Navigation receives caller-built URL maps and never
chooses runtime URLs itself. Runtime ignores preview states. Implementation
uses /owner/workspace/{page} to avoid shadowing fixed session routes.

Implementation and local browser evidence are recorded below. This is UI
completeness, not business feature completeness.

## Implementation evidence

Implemented shared executive and workspace partials, 13 page destinations,
selected navigation, page-preserving language links, local preview navigation,
runtime session guard unchanged, and translated no-actions/connection states.
Period display is static and explicitly unavailable, no fabricated financial
values/charts. The desktop notification link has no fabricated unread count.
System fonts/palette retained; mobile preview-label hidden because the main
preview notice remains visible. No new dependencies or logo invention.

Local full PHPUnit: 835 tests, 365 passed, 470 platform/MariaDB skips,
1758 assertions. Focused preview/guard/workspace: 183 tests, 155 passed,
28 MariaDB skips, 849 assertions before the final preview-note CSS adjustment.
Pint/diff check pass. Real runtime workspace tests require existing isolated
MariaDB CI; both workflow filters now include OwnerWorkspaceTest. Skips are
not database proof. Browser: desktop AR, 320px AR/EN (scrollWidth305 with
viewport320), mobile navigation to reservations, page-preserving language,
loading example, Enter/Escape closes with SUMMARY focus. No live account,
staging deployment, screen-reader or real runtime browser check in this card.

Guard passes: clean-code-guard preserves one owner controller and existing
session service; flat presentation config, no new domain service. test-guard
uses real existing HTTP/DB fixtures, data-driven locale/page/state variants,
and extends existing disabled-guard regression. docs-guard keeps UI navigation
separate from business functionality and live deployment status.

## Fixed-commit review and correction

Claude rejected 9bb3ff6 for M1: child Blade sections rendered before the
layout-defined URL map, causing authenticated home/workspace rendering errors.
MariaDB CI reproduced the failure; the stateless preview was unaffected.
Codex moved all runtime URL values into OwnerController::page() before rendering
and removed the layout definitions in ad3b0df. Claude's targeted read-only
re-review accepted the correction with no remaining must-fix findings.
Final local full suite: 835 tests, 365 passed, 470 platform/MariaDB skips,
1758 assertions; focused suite: 183 tests, 155 passed, 28 MariaDB skips,
853 assertions. Pint/diff passed. All eight push/PR checks passed for ad3b0df.
MariaDB jobs 111167415389 and 111167405112 each passed 470 tests / 6940
assertions before and after the full schema reset, without skips. M1 is closed.
No live deployment, schema operation, gate unlock or account creation occurred.
