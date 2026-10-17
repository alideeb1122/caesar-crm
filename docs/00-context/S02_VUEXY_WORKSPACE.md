# S-02-VUEXY-WORKSPACE

## Scope and authority

2026-10-16 Owner authorizes Codex and Claude to continue operational Vuexy Owner/staff shells, existing department/account creation, handoff and sessions. Read-only source: purchased Vuexy Bootstrap HTML10.12.1, vertical-menu-template-no-customizer. No invented alternative design or demo business numbers. Approved data model and workflow remain unchanged (D-244/D-245/D-246).

Base d3dab52, prior exact tested runtime97bc64aa. Branch feature/s02-vuexy-team-auth. Preserve untracked tools/ops. No hosting cleanup/upload/activation, migrations, SMTP or real account changes in implementation.

## Plan/review contract

Claude supplies bounded read-only plan, then independent runtime review. Codex implements and verifies. Read application view/controller data contracts and purchased source skeleton; avoid rereading historical repository wholesale. Exact ownership is in TASK_BOARD.md.

Targets: Owner and staff layouts/home/sessions, Owner departments/accounts/one-time handoff/unavailable workspaces. Keep all URLs, methods, field names, CSRF, safe old-input/error semantics, pagination, session IDs and secret single-display unchanged. No invented role capabilities. Staff currently has only scoped home/sessions; do not claim staff account administration exists.

Use local core.css and purchased Tabler icons, selectively extend asset importer/provenance if needed. Keep vendor originals untouched; no bulk copying, analytics/customizer/demo JS, external font/CDN requests. Core UI composition: layout-wrapper/layout-container/layout-menu/menu-inner/layout-page/layout-navbar/content-wrapper/container/card/card-body, native form controls and clear labels. Minimal browser glue for menu only, accessible fallback and reduced motion. Use current auth brand variables, not old simulator CSS.

## Gates and current status

Implemented locally, pending independent runtime review and exact-source CI. New shared Vuexy workspace shell/menu plus Owner/staff home, department/account forms, one-time credential handoff, own sessions and unavailable workspace views. Existing backend/auth/schema/routes untouched. Native details mobile navigation requires no custom JavaScript; both navigation surfaces keep the same route URLs. Preview remains unchanged, including its shared legacy partials.

Claude plan session02273ab9-0016-4203-995a-2a6848bb58e8 reached a bounded turn cap, then delivered a read-only closing report. Report discloses source-template/test/copy omissions; Codex inspected purchased index.html skeleton and form-layouts-vertical.html controls and verified imported icon existence. Claude B-tests sessiona21afe99-be48-4d48-be81-4c6b132e59f2 implemented only the four registered presentation tests. Its intermediate 17/21 result predated sessions migration and is superseded by Codex final integration results below. Codex reviewed the full test diff: no skip/security assertion relaxation; UI7 styling contracts deliberately replaced under D246, field/privacy/CSRF/busy/escaping preserved and strengthened.

Local gates: full PHPUnit1063 total,449 passed,614 environment skips,3206 assertions,zero failures; focused presentation/unchanged-preview159 passed1578 assertions; Pint passed; Node6/6; Blade compilation and diff whitespace passed. Local PHP8.5.6 does not replace target PHP8.4/MariaDB CI. No database persistence acceptance claimed from local skips.

Browser QA: 64 synthetic actual-Blade page renders (8 pages x AR/EN x widths1440/768/390/320), no horizontal overflow or external requests/errors. Desktop RTL/LTR sidebar side, keyboard native menu, no-JS320px menu and reduced motion passed. Codex visually inspected Owner home1440px and account form390px screenshots. Renderer/QA artifacts outside Git at requesting workspace outputs/vuexy-workspace-render.php and verify-vuexy-workspace.cjs. Polling is explicitly stubbed at the browser network boundary; no authenticated database-backed E2E/live account claim.

Independent runtime review must read the actual new shared layout, CSS, menu, session partial, all changed owner/staff views and importer/provenance. Snapshot is current uncommitted runtime diff from d3dab52, frozen during review; exact commit/hash and CI recorded after acceptance.

Independent Claude runtime reviewfe86c66c-80d8-4801-816c-33b8ad656553 ACCEPT, no blockers, read-only. Reviewer inspected all scoped runtime files and dependent controller/components/scripts; did not rerun gates or compare template byte-for-byte. Codex accepted optional findings1-3 and adjusted the actual core --bs-menu-width token to17rem, added desktop navigation landmark, and restored Owner global notifications entry with honest unavailable copy. Staff no-store/title observations are pre-existing and separate from this presentation slice; no HTTP/security behavior changed. Final rerun and targeted confirmation of these three presentation adjustments precede commit.

Final targeted Claude confirmation: ACCEPT still holds, no new must-fix; readOnlyViolation=false for plan/initial review/delta. No active path lock. Final local rerun1063/449passed/614environment-skips/3210assertions, Pint and64synthetic browser renders passed after adjustments. Composer validate/audit, configuration/route/view cache+clear passed. Git diff against d3dab52 proves no app/routes/database/config/bootstrap/composer/workflow changes. Auth/source asset fingerprints are covered by unchanged VuexyAuthPresentationTest. Repository privacy independently confirmed with authenticated GitHub REST metadata; connected-plugin404 was not treated as evidence of repository visibility. Exact commit/CI still pending, no publication claim.

## Owner schedule and publication handoff

Do not automatically edit the native sheet. Recommended task1 (login/recovery/staging) remains in progress: unified login/setup/email implemented, password recovery/admin reset and publication not finished. Task2 (Vuexy/departments/accounts) awaits final CI and hosted acceptance after this local reviewed implementation; no claim of all HR/head account-administration workflows. Remaining schedule unchanged.

Cumulative next staging candidate includes prior unified login/Owner no-TOTP/setup/email plus this real operational presentation. It does not include operational visa/bookings/attendance or recovery/reset, and needs no new migrations. Before any upload recheck real hosting inode/quota/current/working rollback, verify exact immutable artifact and clean only separately approved obsolete CRM releases. Preserve email/private user data. No hosting or sheet write performed here.

## First exact-source CI follow-up

cb13a55ec20c2b4297279aabe9fec2179785b024 pushed to private feature/s02-vuexy-team-auth (not main/hosting). CI38818501398 PHP8.4/secrets/production bundle succeeded. MariaDB38818501427 ran556 tests8371assertions and found25 stale UI7 view expectations in OwnerWorkspaceTest:24 bilingual workspace cases expect two duplicate logout forms/old rail classes, one home case expects superseded simulator executive composition. No runtime/database/skip-filter correction is justified by these failures. Codex updates only those presentation assertions to the accepted Vuexy layout, retaining exact login/session/locale/CSRF/no-workspace-write/unknown-route guards; independent targeted review and new exact-source CI required. First artifact12011143245 is NOT accepted for publication while MariaDB is red.

Claude targeted OwnerWorkspaceTest compatibility review ACCEPT, no security/CSRF/access assertion removed. Proactive test sweep found two stale UI7 body/CSS chains in StaffHttpTest before the later CI group could run; Codex switches only those to Vuexy body/style and adds no-reference-asset assertions. No runtime, database, workflow filter, skip or gate weakened. Both test files require exact-source CI; first red result remains historical evidence, not success.

Targeted Claude confirmation accepted both test diffs, read-only; PHP syntax/Pint/diff pass, repeated localfull1063/449passed/614environment-skips3210assertions unchanged. No runtime edits after cb13a55. Next corrected exact commit and strict rerun; no hosting operation.

## Final exact-source acceptance

- Reviewed/tested source: `87ff111a7874696493dc1ad91db68713db7cb252`, private branch `feature/s02-vuexy-team-auth`. Runtime is unchanged from the accepted cb13a55; later correction changes test presentation expectations only. No merge or hosted activation.
- [CI38819118510](https://github.com/alideeb1122/caesar-crm/actions/runs/38819118510): PHP8.4, secrets and immutable production build SUCCESS.
- [MariaDB38819118654](https://github.com/alideeb1122/caesar-crm/actions/runs/38819118654), job116711066689 SUCCESS: strict identity556 tests8524assertions before and after full recreation; staff email42/735 and activation/sessions/department34/554 before and after recreation; all intermediate rollback/recreation checks passed with original fail-on-skipped/empty/warning safeguards. Group/rerun counts overlap; do not add as unique tests.
- Production artifact12012521719: `crm-release-push-87ff111a7874696493dc1ad91db68713db7cb252`,13383072bytes, archive digest `sha256:009bc21f6f07fc54140aca2d3ed73dc20c8a6cc48de2b9534b3f060f8c8ce64d`. Metadata and build gate verified; not independently downloaded/extracted/hashed for a future upload. Artifact/archive digest is not an inner bundle hash.
- Local full1063/449passed614environment-skips3210assertions; Pint/Node6/Composer validate+audit/config/routes/Blade/diff and64browser render checks remain as recorded above. Local skips are not DB proof; the successful exact-source strict job supplies DB evidence.
- Read-only plan/reviews report readOnlyViolation=false; test implementation was explicitly separate and reviewed by Codex. No active Claude session ownership remains.
- All code/documentation captured in Git. Any later docs-only checkpoint records this exact tested runtime and is not a new tested application release. User-owned tools/ops remains untracked/untouched.
- Recovery/admin reset remains unimplemented and is next; staff administration beyond already existing capabilities and operational visa/bookings/attendance are not claimed complete. Staging needs fresh capacity/current/working rollback and download/verification of this exact artifact or a rebuilt reviewed candidate if expired. No hosting/schema/live account/SMTP/sheet changes made this turn.

Password recovery/admin reset follow as separately scoped security implementation; do not mark that work completed by restyling these pages. After accepted local UI report exact sheet status and cumulative staging candidate; recheck hosting capacity/current/rollback before any later authorized upload.
