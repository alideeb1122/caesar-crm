# S-02-ORG1c-3 and UI6

2026-10-09 Owner authorizes completing the next real identity slice and publishing approved new UI including Owner and all existing authentication/setup states. Codex owns implementation; Claude read-only plan/review first. Base: current feature/s02-staff-first-login, clean tracked tree at registration (user tools/ops untracked preserved).

## Contract

- Preserve all Owner TOTP/recovery/login security and code counters.
- No database shortcuts; staff changed-password and verified email gate activation, audit and history atomically.
- Inactive department leader setup needs a clearly defined non-operational waiting state before Owner department activation; employees cannot gain access through it.
- Operational sessions reuse reviewed security semantics with explicit staff purpose/isolation, two-device limit, 60-minute idle/12-hour absolute, role/department revalidation and server-side guards.
- First complete minimal staff landing by scope, not fictional operational features.
- Automatic verification delivery remains bounded and leased; unknown delivery is not blindly resent. Staging scheduler installed only after configuration/path/readiness review and operator evidence.
- Port approved visual reference, not simulator data/functions. Existing pages include Owner dashboard/accounts/departments/sessions and all login/password/email/TOTP/recovery/device-choice/expiry/denied/validation states.
- Review/test/immutable artifact/capacity/rollback/live acceptance before claiming deployment.

## Current phase

2026-10-09 candidate code complete. Claude UI6 sessionc8d8f1ef stayed within eight allowed files; Codex integrated staff theme. Independent Claude669f0079 readOnlyViolation=false found P1-1: SQL statement-start clock may expire during lock wait. Fixed by reading fresh DB UTC after locked staff session fetch and rejecting both deadlines before every callback; real-MariaDB regression asserts unchanged row/browser invalidation. Targeted re-review ACCEPT, no blockers. P2 canonical remembered code and isolated reason retention also addressed. Final local PHPUnit1029/409 passed620 environment skips2277 assertions; Node5/Pint/diff/Blade pass. Strict MariaDB is still required; no deployment yet. Chrome connection recovered; cPanel fresh File Usage162483/200000 differs from path-entry count208002 (unique-inode check pending), no deletion.

Claude plan c6b500e5 accepted with readOnlyViolation=false. No live modification yet. Codex implements 3a first, then isolated staff sessions and scheduler; UI6 can proceed in parallel on non-overlapping presentation files. No schema changes.

## Registered implementation ownership

Codex verification follow-up: StaffActivationTest, OwnerDepartmentActivationTest, StaffSessionsTest, StaffHttpTest, StaffLoginTest, StaffPresentationTest, IdentityMailScheduleTest; OwnerDepartmentsPresentationTest updated only for the newly authorized activation control, retaining escaping and create-status protections. Strict MariaDB workflow includes the new persistence suites before and after reset. Claude UI6 completed within its eight-file boundary; Codex owns integration adjustments after review.

Codex 3a: app/Identity/StaffActivation.php; app/Organization/Departments.php; app/Http/Controllers/{StaffFirstLoginController,OwnerController}.php; routes/web.php; resources/views/identity/staff-first-login/step.blade.php; resources/views/owner/departments.blade.php; lang/{ar,en}/{staff_first_login,owner_departments}.php; tests/Feature/{StaffActivationTest,OwnerDepartmentActivationTest}.php and strict MariaDB workflow.

Codex 3b: app/Identity/{UserSessionRows,StaffScope,StaffSessions,StaffLogin}.php; mechanical OwnerSessions delegation only; controllers/Concerns/ResolvesLoginDevice.php and mechanical OwnerLoginController extraction; StaffLoginController/StaffController/EnsureStaffSession; identity HTTP guards; staff/login/session routes and views; lang/{ar,en}/staff.php; associated staff tests. Existing Owner tests remain unchanged. Prepared leaders may log into a non-operational waiting landing for inactive departments; employees may not. Keep remember-code option, never remember credentials. Separate staff login linked visibly from Owner login avoids changing Owner TOTP.

Codex 3c: routes/console.php; IdentityMailScheduleTest; operator scheduler runbook. Staging-only every-minute leased bounded commands; no scheduler lock file, no automatic Production schedule. Cron must be verified/installed through trusted operator.

Claude UI6 bounded presentation assistance: public/css/caesar-ui.css; resources/views/layouts/auth.blade.php; identity/{owner-login,onboarding,staff-first-login}/layout.blade.php; resources/views/owner/layout.blade.php; lang/{ar,en}/caesar_ui.php. Assets copied by Codex to public/ui. Preserve forms, field names, CSRF, scripts, route semantics and Owner security. No controllers/routes/step/departments/runtime services/tests/docs edits by Claude. Codex reviews and visually verifies all results before landing. Existing CSS stays as structural fallback, new CSS overrides only live selectors; no fixture JS/data shipped.

First activation uses existing audit/history schema, separate staff service to avoid unnecessary Owner churn. Department activation always requires a reason as safe consistent administrative audit detail, not a new role/grant. SVG icons reused; no new icon runtime. Reference selector map: .auth/.auth-form-side/.auth-visual -> shared identity layout; .rail/.topbar/.owner-content -> existing .sidebar/.topbar/#content; .card -> .panel/.operation-tile. Assets: approved logo, full-height travel office image, licensed Arabic font. Gold/navy/warm-white, no fake charts/financial data.
