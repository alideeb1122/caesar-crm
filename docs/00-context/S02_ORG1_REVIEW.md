# S-02-ORG1 — Organization and staff access

## Approved outcome

Owner approved UI4 and asked to start departments, staff accounts and permissions. D-238 removes TOTP from HR/head/employee in v1; Owner TOTP remains unchanged. Other approved credential, verified recovery email and session protections are not waived.

## Current evidence

Working checkout D:/caesar-crm-s02-owner-email, base HEAD 41a4edfecdb4a9e5c277b4123564c3795e3fd97c. Existing dirty UI4 and recovery documentation belong to previous work and must be preserved. ORG1a and ORG1b implemented locally; ORG1c/d not implemented.

Existing departments/roles/users schema and account-code reservation are present. Runtime login/session/onboarding services are Owner-specific. Owner workspace pages are nonfunctional business placeholders. No local MariaDB runtime available; never use SQLite or mocked persistence as proof of MariaDB locking or constraints.

## Planning request for Claude

Read-only targeted planning, no application changes or commands. Read the identity organization data-model, roles matrix, current OwnerLogin/OwnerSessions/onboarding services and controllers, relevant migrations and fixtures. Propose the smallest coherent, reviewable slices delivering actual department/account creation and first staff login with fixed roles and department scope, not a dynamic permissions editor.

Preserve D-035 permanent codes, D-036 temporary credential handoff, D-038 session cap/expiry/invalidation, D-084 administrative scope, D-088 role grants/no self-management, D-171 mandatory verified recovery email, D-180 fixed role policies, D-238 Owner-only TOTP. Allow HR grants only by Owner; no ordinary Owner creation. Ground transport is a bookings workflow, not automatically a new organizational department.

Return exact implementation paths, dependencies, transactional boundaries, reused services versus Owner-only seams, acceptance/denial tests, local/MariaDB verification plan, and only genuinely blocking business questions. Avoid requesting already approved decisions. No live users, deployments, schema execution, credentials, old system access, or modifications. Codex implements and checks the plan before code, then Claude reviews.

## Planning checkpoint

Claude read-only planning completed in session 6d7ac72a-2e99-4712-b565-a99486e3cd66. The first call hit its reading-turn limit; the resumed call returned the plan, not a code review or runtime acceptance. No application code changed.

Codex selected ordered slices: ORG1a Owner department creation/list (inactive initially per D-190); ORG1b Owner account creation and one-time temporary-credential handoff; ORG1c staff first login/password/email/session and department activation; ORG1d account creation by HR/heads within the approved matrix. Preserve UI4/recovery dirty changes; do not bundle them into a new review silently.

First implementation candidate paths: app/Organization/Departments.php, app/Http/Controllers/OwnerDepartmentController.php, narrow locked-actor seam in app/Identity/OwnerSessions.php, owner departments view and bilingual language files, routes/web.php, department feature tests and supporting fixture cleanup. Exact paths are to be registered before implementation; no new schema needed for this first slice. Owner is revalidated inside the write transaction and creation/audit commit atomically. Codes unique/immutable, no deletion or activation until a qualifying head is active. No business features accessible while department is inactive.

Later planning points to resolve before their affected slices: reuse security-critical session/email/password services without weakening Owner behavior; decide staff recovery-code representation because existing schema links codes to TOTP; avoid treating a proposed separate staff login URL as an approved permanent UX decision. Suspension/reset/transfers/role-change mutations and associated last-head safeguards are separate lifecycle work, not completed by create/login.

## ORG1a code review

Claude session 81ba971b-8d2e-426e-a756-7418f4039509 returned ACCEPT/no must-fix after bounded resume; source/schema and transaction review only, not runtime acceptance. Optional readable field labels, integer audit order, Unicode whitespace names and out-of-range page copy addressed by Codex, with inline errors. The first inline directive change caused two Blade rendering failures; simplified attribute expressions restored both AR/EN tests. MariaDB remains unrun. Existing UI4 and recovery not re-reviewed. Form/page rendering remains test-verified rather than a new browser visual pass.

Code scope is registered in TASK_BOARD. OwnerController reused rather than introducing a second presenter/controller. Departments uses locked actor seam for reads/writes, a unique insert (database arbiter) and atomic audit. Inactive creation only; whitelist drops supplied status. Exact changed code: Departments.php; OwnerSessions transactionAsCurrent wrapper; OwnerController departments/createDepartment/page fields; owner department routes; department view, languages and scoped CSS; layout/navigation department link/title; tests OwnerDepartmentsTest and OwnerDepartmentsPresentationTest; ActiveOwnerTestCase department cleanup. No new migration. Local full suite 377 passed/493 environment skips/1933 assertions; department tests 2 passed/4 MariaDB skipped. Code review launched read-only; no acceptance yet. No deployment or live data.

## ORG1b code review

Final source review 2026-10-04 ACCEPT in Claude session 81ba971b. Three should-fix items closed: precomputed pure ownerPageData then direct handoff response, no post-commit DB/session/page work; role lookup uses lockForUpdate current read; secret check scans actual HTTP session files. Added real-MariaDB read-outage regression at audit boundary. The initial review did not inspect all presentation files; Codex locally rendered AR/EN account/handoff templates and safe GET language target, validated protected routes and shared shell regressions. D-125 and D-173/D-191 already settle multiple heads and ordinary HR employees; no new user decision sought. Persistence/concurrency/CI remain unverified without isolated MariaDB. No staff login, live account, deployment or permission mutation endpoint claimed.

Read-only Claude review resumed in the existing ORG1a session, targeted to StaffAccountPolicy/StaffAccountCreation, OwnerController accounts actions and page extras, protected routes, accounts/handoff views, layout safe GET language link, bilingual labels, scoped CSS, new account feature/presentation and policy tests, and fixture sequence/self-reference cleanup. Staff activation/login, lifecycle actions and HR/head actor routes are deferred, not claimed implemented. Existing AccountCodeReservation is unchanged and called before the write transaction. No schema changes. Code after namespace reserve may fail leaving a gap by design; no code reuse. Role creation occurs within account/audit transaction. No ordinary Owner grants; HR department code is HR per selected plan. Local focused 16 passed/13 MariaDB skips; full 394 passed/504 environment skips/1980 assertions. No real database acceptance or deployment. Review pending.
