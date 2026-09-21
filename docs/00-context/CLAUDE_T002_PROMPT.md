# Claude Prompt — T-002 Open-Source Reuse Assessment

Use `/project-lifecycle` in **Continue Mode** for `D:\caesar-crm`. Do not bootstrap, restructure, install, or implement the application.

You are the planning and architecture reviewer for task `T-002`. Your goal is to determine, with current first-party evidence, which open-source CRM code and Laravel packages can safely reduce implementation work without weakening or replacing Caesar CRM's approved business requirements.

## Mandatory reading order

Read these files before researching candidates:

1. `CLAUDE.md`
2. `AGENTS.md`
3. `CONTEXT.md`
4. `docs/00-context/CURRENT_HANDOFF.md`
5. `docs/00-context/DECISIONS.md`
6. `docs/00-context/PROJECT_STATE.md`
7. `docs/00-context/TASK_BOARD.md`
8. `docs/01-planning/OPEN_SOURCE_REUSE_REVIEW.md`
9. `docs/01-planning/REQUIREMENTS.md`
10. `docs/01-planning/ROLES_PERMISSIONS.md`
11. `docs/01-planning/PRE_IMPLEMENTATION_GATE.md`
12. `docs/02-architecture/ARCHITECTURE.md`
13. `docs/02-architecture/DATABASE_STRATEGY.md`

Treat every decision marked `معتمد` as fixed. Do not rewrite an approved decision. If a candidate conflicts with one, record the conflict and reject or constrain the candidate.

## Business fit that must be tested

The recommendation must preserve all of the following rather than forcing the business to fit a generic CRM:

- A new independent internal system; `D:\visa`, `D:\RES`, and `D:\دوام` remain read-only references and operationally independent.
- Laravel is mandatory; a pure-PHP application is prohibited.
- Version-one modules: visa requests, reservation tickets, ground transport, and one shared attendance/HR module for every department.
- Approximately 25 employees and 4–10 concurrent users on the current host.
- Roles and isolation: employee sees only records they created; department heads have module-specific authority; HR is special; Owner has company-wide executive visibility.
- No employee-to-employee record transfer; the creator remains responsible.
- No central customer profile in version one.
- Financial values remain in their original currency and all totals are separated by currency; no FX conversion.
- Up to 10 private attachments per record, each up to 10MB, with approved image/PDF types.
- Reliable finance notification delivery with retry, idempotency, and visible failure recovery.
- Arabic/English UI with RTL support.
- MariaDB 10.11.18, cPanel/shared hosting, 2GB memory, 20 entry processes, and the documented file-count/I/O limits.
- Portability, backup/restore, auditability, testing, CI/CD, and a future hosting migration must remain possible.

## Candidate groups

### A. Complete CRM foundations

- Evaluate `krayin/laravel-crm` as the mandatory first candidate.
- You may add up to three other serious candidates only when they are Laravel/PHP based, have an explicit license permitting commercial modification/distribution, are actively maintained, and could plausibly run in this environment.
- Do not pad the list with unrelated sales CRMs or abandoned repositories.

For each complete candidate, identify what must be retained, removed, replaced, or written for Caesar CRM. Pay special attention to generic leads/customers/pipelines, because version one explicitly has no central customer record.

### B. Laravel components

Evaluate at minimum:

- An official Laravel starter/authentication path and whether Fortify and/or Sanctum is actually needed.
- `spatie/laravel-permission`.
- `spatie/laravel-activitylog`.
- `spatie/laravel-medialibrary`.
- Filament for administrative panels.
- A compatible backup package only as an application-level supplement; it must not be presented as a replacement for off-server backups, JetBackup, `mysqldump`, or restore testing.
- Maintained export/PDF packages only if there is a concrete need and a compatible option.

Do not recommend a package merely because it is popular. Verify its latest stable release or current supported branch, license, PHP/Laravel compatibility, maintenance status, known architectural constraints, and relevance to our requirements.

## Required comparison

Compare these two strategies directly:

1. Fork/build on a complete open-source CRM.
2. Build the Caesar domain modules on a clean Laravel modular monolith while reusing selected packages for commodity capabilities.

The comparison must cover:

- Business-rule fit and amount of irrelevant code.
- Security and permission isolation.
- Upgrade and vendor-divergence risk.
- Shared-hosting resource fit.
- Arabic/RTL and bilingual UI effort.
- Testability and migration portability.
- Commercial redistribution/license obligations.
- Which categories of work are genuinely saved and which remain custom.
- A conservative effort-saving range, clearly labeled as an estimate and explained by category rather than presented as certainty.

## Evidence rules

- Use current official repositories, official documentation, release pages, and license files as primary evidence.
- Record URL, checked date, version/branch, license, and exact runtime requirements for every shortlisted candidate.
- Separate verified facts from inference and recommendation.
- If a fact cannot be verified, mark it `Unverified`; do not guess.
- Do not expose or copy secrets or production data.

## Allowed modifications

You may modify only:

- `docs/01-planning/OPEN_SOURCE_REUSE_REVIEW.md`
- `docs/01-planning/OPEN_SOURCE_CANDIDATE_MATRIX_T002.md` — create this file.
- `docs/00-context/CLAUDE_T002_HANDOFF.md` — create this file.
- The `T-002` status/result text only inside `docs/00-context/TASK_BOARD.md`.

All other files are read-only for this task. If another file needs a change, list the proposed change in the handoff instead of editing it.

## Forbidden actions

- No application code, scaffolding, Composer installation, package installation, cloning into the project, database creation, migrations, deployment, commit, push, or production change.
- No write/edit/delete inside `D:\visa`, `D:\RES`, or `D:\دوام`.
- No decision may be marked approved; the Owner and Codex will review your recommendation.
- Do not start `P-03` or any unrelated planning topic.

## Required outputs

1. Expand `OPEN_SOURCE_REUSE_REVIEW.md` with evidence-backed findings and a clear preliminary recommendation.
2. Create `OPEN_SOURCE_CANDIDATE_MATRIX_T002.md` with a concise comparison table and requirement-coverage matrix.
3. Create `CLAUDE_T002_HANDOFF.md` containing:
   - task and phase;
   - executive conclusion;
   - files and sources reviewed;
   - verified facts versus inferences;
   - ranked candidates and rejected candidates;
   - exact work that can be reused;
   - exact work that remains custom;
   - hosting, license, security, and upgrade risks;
   - open questions;
   - proposed ADR wording, without approving it;
   - the action requested from Codex and the Owner.
4. Update only the T-002 row/result in `TASK_BOARD.md` to `بانتظار مراجعة Codex` when finished.

Stop after the planning handoff. Do not implement the recommendation.
