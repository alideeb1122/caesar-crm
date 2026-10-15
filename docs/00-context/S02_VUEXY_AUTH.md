# S-02-VUEXY-AUTH

## Authority and boundary

Owner authorized implementation and documentation on 2026-10-15 after D-244/D-245/D-246. Database design and business workflow are settled; inspect implementation conformance, do not redesign them. The purchased Vuexy Bootstrap HTML templates are read-only source references, not an authentication package to replace our existing domain/security logic.

Base: `3663d80`, branch `feature/s02-vuexy-team-auth`. Preserve unrelated untracked `tools/ops/`. Local implementation only until independent review, real database gates, exact build and hosting capacity/rollback checks. No legacy-system writes or live account changes.

## First Claude assignment

Read all first-party application code, routes, middleware, configuration, views, browser scripts and migrations in bounded batches. Read the approved identity schema and relevant decision records. Provide an explicit file coverage inventory, separating vendor/build assets and tests from application code. Identify actual existing versus missing recovery features. Do not claim full review after sampling files.

Return an implementation map for unified login and Owner TOTP removal: state transitions, first setup, active sessions, two-device choices, role/department isolation, old endpoints, bootstrap and recovery impact. Preserve account data and historical schema. Separate settled business rules from genuine contradictions that require owner input.

## Work split

The initial read-only pass is complete, with coverage omissions and follow-up recorded below. Claude implemented Identity Package A; Codex reviewed the actual service and test changes and owns runtime integration. Claude now owns the registered HTTP/test/CI migration paths, not runtime files. Exact live ownership is in TASK_BOARD.md. Codex independently reviews Claude's test changes; Claude independently reviews Codex's HTTP/presentation changes before acceptance. No two writers own the same path concurrently.

## Acceptance

- One role-neutral login with account code and password; no role selector, no user-controlled role dispatch and no code-only login.
- Pending accounts continue restricted setup. Verified active accounts reach only their permitted workspace. Suspended/terminated/locked accounts remain denied as applicable.
- No Owner authenticator requirement after the new policy is implemented. Do not merely hide the screen, enable old bypasses, erase historical data or weaken password/email/session controls.
- Preserve account enumeration resistance, CSRF, password secrecy, same-browser verification and separate setup/link deadlines, two-device limit, expiration and revocation.
- Vuexy source components for actual existing login/setup/email/session/team/departments pages, not demo numbers or invented layouts. Arabic IBM Plex Sans Arabic, navy/gold/pearl, real logo, RTL form right / English form left. Illustration replacement deferred.
- Busy/disabled-submit, validation, success, forbidden, expired and unavailable states; desktop/mobile, keyboard, zoom and reduced motion.
- No claim of password recovery delivery or administrative reset unless actually implemented and tested. Any missing subflow remains explicit.

## Verification and evidence

- Baseline local `php -d extension=zip vendor/bin/phpunit --display-warnings`: 1036 total, 416 passed, 620 environment skips, 2486 assertions. PHP CLI is 8.5.6 here; target CI remains PHP 8.4. Pint and six Node feedback tests passed. No MariaDB test result claimed.
- Claude initial inventory/plan session `df4c5e66-cd08-411b-9235-c77e8c772f6e`, report artifact outside Git at `C:/Users/DELL/AppData/Local/Temp/caesar-vuexy-auth-plan-20261015/result.json`. Its coverage explicitly omits some config, Arabic copy, components and collaboration reading; full-code reading is not yet claimed. The next assignment completes those omissions before implementing A.
- Read-only tripwire reported changes because Codex added the documented asset importer, assets and policy/product notes during the read. Actual working-tree paths match these known Codex writes; no Claude edits are attributed or silently called a clean read-only run.
- Plan confirms no schema migration is needed for D-244/D-245. Missing password recovery/admin reset remain separate unimplemented functions, not broken links to ship.
- Repository visibility was checked through authenticated GitHub repository metadata: `alideeb1122/caesar-crm` is private. No credentials were printed or saved. The connector's unauthenticated/inaccessible 404 was not treated as proof of visibility.
- Selective asset importer produced 11 local files (1,923,261 bytes) with SHA256 manifest in `VUEXY_ASSET_PROVENANCE.json`. No paid package bulk copy, demo data, remote font requests or vendor JavaScript introduced. Original source stays untouched.
- Codex Vuexy auth layout is implemented locally with role-neutral login copy and a real POST/CSRF form, shared busy feedback and local IBM Plex font. New presentation tests: 3 passed / 86 assertions. Existing staff presentation/boundary focused run plus new tests: 21 passed / 237 assertions. This is presentation verification, not completed role-routing acceptance.
- Headless Chrome verified `/login` at 1440/768/390/320 pixels in AR/EN, actual form side right/left, password reveal/conceal, no horizontal overflow, no page/asset error and no external request. Screenshots and QA script are outside the repository in the requesting workspace's `outputs/vuexy-brand-preview/` (`runtime-login-*`, `verify-runtime.cjs`). Local app server: loopback8799, synthetic process-only key/config, no live database. Shared setup/email screens use the same shell; protected state acceptance remains pending.

## Reviewed candidate checkpoint — 2026-10-15

- Claude Package A implemented Identity after completing inventory omissions; report: `C:/Users/DELL/AppData/Local/Temp/caesar-vuexy-auth-implement-20261015/result.json`. Purchased source/prototype was inspected by Codex, not Claude. No claim that all vendor code was read.
- Claude Package B migrated HTTP and strict-CI tests; report: `C:/Users/DELL/AppData/Local/Temp/caesar-vuexy-auth-http-tests-20261015/result.json`. Codex reviewed actual changes. Obsolete TOTP-login/recovery tests retired under D-245; historical schema/algorithm tests remain; no new environment skip introduced.
- Fresh independent Claude runtime review `90a35fa4-e64c-42a4-8c83-9f6e02c02d6f`: ACCEPT, no must-fix. Report: `C:/Users/DELL/AppData/Local/Temp/caesar-vuexy-auth-runtime-review-20261015/result.json`. Reviewer read current files, not a Git diff, and did not run tests/hash assets/render pages; Codex owns that evidence. Known concurrent test/document writes triggered the read-only tripwire; no pristine-tree claim.
- Final local suite: **1057 total / 443 passed / 614 environment skips / 2936 assertions / zero failures**. Output: `C:/Users/DELL/AppData/Local/Temp/caesar-vuexy-auth-final-local.txt`. Pint, six Node tests, JavaScript syntax, Blade compilation, asset hashes and diff whitespace passed. Local PHP8.5.6 does not replace PHP8.4/MariaDB CI.
- Canonical `/login` handles supported roles/statuses. Legacy GETs redirect; legacy POSTs call the same dispatcher. Pending setup grants no operational session. Owner TOTP endpoints removed, not hidden; historical rows and migrations unchanged. Owner v1 session/proof stamps require reauthentication under v2.
- This candidate ports existing **authentication/setup/email/device-choice** screens only. Operational Owner/staff shells, team/departments Vuexy migration and missing password-recovery/admin-reset remain follow-up work; do not call all screens migrated or recovery operational.
- Licensed assets retain original bytes through `.gitattributes -text`; the upstream OFL license whitespace is preserved explicitly, rather than editing its contents or invalidating the provenance hash on Linux checkout.

Final acceptance pending. `.github/workflows/ci.yml` and `mariadb-contract.yml` remain authoritative; skips are not database proof. Next: exact candidate commit and private-branch CI. No hosting upload/cleanup, SMTP/account mutation or database change has occurred.

First exact candidate `f60f1ab`: CI38710866284 PHP8.4/secrets/bundle passed. MariaDB38710866395 ran556 tests/8562 assertions and found two HTTP-test harness failures: the setup no-business-write helper was incorrectly used for an operational page that renews session activity; retired404 routes correctly omit StartSession, so inspecting a fresh empty container store before a real route reload falsely reported session loss. Codex corrected only those two tests, preserving restricted setup GET no-write checks and asserting persisted session survival after a real Owner page reload. Real DB rerun required; first run is not accepted.

Follow-up `d742a93`: targeted Claude90a35fa4 ACCEPT for both test corrections (report `C:/Users/DELL/AppData/Local/Temp/caesar-vuexy-auth-ci-review-20261015/result.json`); runtime unchanged. Read-only tripwire coincided with Codex staging/commit, not an unattributed runtime edit. CI38711384297 PHP8.4/secrets/bundle passed; MariaDB38711384299 passed core identity and staff email, then exposed one new polling-test header mismatch: middleware returns302 for normal HTML and401 for AJAX JSON as designed. Test now sends the exact Accept/X-Requested-With headers used by `owner-session.js`, then clears them and independently checks HTML redirect. No runtime or CI filter/skip relaxed. Final strict rerun remains required.

Additional loopback Chrome check passed keyboard access to the skip link/main,720px effective-width layout and reduced-motion duration. This is not a claim of operating browser zoom controls or live authenticated E2E.
