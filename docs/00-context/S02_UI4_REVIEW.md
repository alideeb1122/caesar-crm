# S-02-UI4: Owner shell and compact overview

## Scope and approval

User approved implementation after specifying icons, hover-expanding navigation, greeting, notification bell, one language switch, compact clickable department summaries, and gentle motion. Source of truth: D-237 in DECISIONS.md; PRODUCT.md remains the product context. No hosting, auth, schema, or business-function changes.

Base HEAD: 41a4edfecdb4a9e5c277b4123564c3795e3fd97c. Review only UI4 working-tree paths listed in TASK_BOARD.md; pre-existing credential-recovery and release documentation changes are unrelated and must remain preserved. No commit or push yet.

## Implementation

- Shared SVG icon component and header/greeting partials serve preview and runtime. Current owner names remain escaped Blade output, with bilingual fallback.
- Desktop rail overlays content on expansion rather than moving the grid; opacity/transform animate labels. Hover, focus, and click are supported, Escape collapses the rail. Mobile retains native details navigation.
- Homepage lists four clickable departments with explicit unavailable/loading/failure text, not fabricated counts. Follow-up details remain accessible in a closed native details element.
- Notification dot renders only with a positive unread count supplied to the view. There is no notification data service in this slice; runtime leaves the marker absent and labels the source unavailable. No unread data is invented.
- Single language link preserves page and preview state. No external fonts, icon CDN, animation library, or new dependency.

## Verification and limits

Initial targeted suite: 166 tests, 138 passed, 28 MariaDB-dependent tests skipped, 880 assertions. Pint, node syntax, git diff whitespace checks pass. The previous order assertion was updated to reflect the explicitly approved compact overview, without removing data-isolation tests.

Final local suite, run directly with process-only ZIP extension (`php -d extension=zip vendor/bin/phpunit --no-progress`): 864 tests, 375 passed, 489 environment-dependent skipped, 1913 assertions. Earlier Artisan runs failed because its child PHP runner did not inherit the ZIP extension flag; no global PHP configuration was changed.

Browser verified desktop rail expansion/collapse (76px/272px), unchanged positions of all 14 navigation links after expansion, Escape leaving focus in main content, single language switch, mobile menu/Escape and AR/EN at 360px without horizontal overflow. Pointer hover and reduced-motion behavior were inspected in code, not automated with real pointer input. No real account login or MariaDB runtime rendering verified locally. No publication or production-readiness claim.

Independent Claude read-only review session 75522ef2-7fe3-4702-9035-15812b54e4b2: ACCEPT after R1 skip-link stacking, R2 AA gold contrast, R3 stable navigation layout, R4 Escape focus fixes. Optional long-label wrapping was then removed using nowrap/ellipsis and all link positions were rechecked in the browser. No credential or auth changes.

Review: navigation focus/hover/touch and AR/LTR behavior, reduced motion, SVG accessible names, no phantom unread/counts, escape and preserved routing/CSRF/session protections, test coverage and maintainability. Do not run server commands or mutate accounts, docs outside scope, or Git state.
