# Claude Planning Review Prompt — T-003

## Role and boundary

You are the planning and review specialist for Caesar CRM. This is a read-only evidence review, not an implementation task.

- Do not write application code, install Laravel or packages, create a database, deploy services, change hosting, commit, or push.
- Do not edit `D:\visa`, `D:\RES`, or `D:\دوام`; they are read-only evidence sources.
- Do not change approved decisions. Identify conflicts and return recommendations to the owner for approval.
- Do not edit Caesar CRM planning documents during this round. Return one structured English report in the coordination conversation so Codex and the owner can review it first.

Use the Claude delegation workflow and the project-lifecycle continuity rules. Re-read current source-of-truth files from disk; do not rely on the old conversation summary.

## Required reading

Read these in order:

1. `D:\caesar-crm\CLAUDE.md`
2. `D:\caesar-crm\AGENTS.md`
3. `D:\caesar-crm\CONTEXT.md`
4. `D:\caesar-crm\docs\00-context\PROJECT_STATE.md`
5. `D:\caesar-crm\docs\00-context\DECISIONS.md`
6. `D:\caesar-crm\docs\00-context\TASK_BOARD.md`
7. `D:\caesar-crm\docs\00-context\CURRENT_HANDOFF.md`
8. `D:\caesar-crm\docs\01-planning\PRE_IMPLEMENTATION_GATE.md`
9. `D:\caesar-crm\docs\01-planning\REQUIREMENTS.md`
10. `D:\caesar-crm\docs\01-planning\ROLES_PERMISSIONS.md`
11. `D:\caesar-crm\docs\01-planning\CORE_WORKFLOW_PARITY_BASELINE.md`
12. `D:\caesar-crm\docs\01-planning\PLANNING_BACKLOG_T001.md`
13. `D:\caesar-crm\docs\02-architecture\ARCHITECTURE.md`
14. `D:\caesar-crm\docs\02-architecture\DATA_MODEL.md`

Then inspect the relevant source in `D:\visa`, `D:\RES`, and `D:\دوام` only where needed to verify a recommendation.

## Review objective A — answer the remaining planning questions

For every open question in `PROJECT_STATE.md`, provide:

1. verified current behavior and exact source evidence;
2. your recommended Caesar CRM v1 decision and why;
3. alternatives and material trade-offs;
4. whether this blocks the first code baseline, blocks launch only, or can be deferred;
5. the exact owner decision still required, if any.

Pay particular attention to:

- who may void or archive a visa request or reservation ticket before and after Finance delivery;
- approval of visa change requests inside CRM versus a signed email link;
- visa transport fields versus the dedicated ground-transport workflow;
- ground transport states, reminders, arrival confirmation, and its separate Finance recipient;
- attendance rules: 36-hour open-session cap, completed regular shift before overtime, four-minute checkpoints with mandatory notes, and leave rules;
- HR announcements and employee files;
- notification recipients, channels, priorities, mute/quiet-hour rules, tasks, and escalation;
- reservation attachment formats versus the narrower approved CRM list;
- unit reports, historical corrections, export rights, owner summary ordering, and account language;
- remaining owner and security decisions;
- whether AI report interpretation and the airline-platform API should be deferred from v1.

Do not reopen D-033, D-034, D-047, D-050, or D-051 unless current source proves a direct contradiction. Preserve existing employee workflow and financial semantics.

## Review objective B — ONLYOFFICE and the external VPS

Inspect the current employee-file and ONLYOFFICE work in `D:\دوام`, including at minimum:

- `admin-files.php`
- `admin-files-onlyoffice.php`
- `admin-file-onlyoffice-source.php`
- `admin-file-onlyoffice-callback.php`
- `admin_files_schema.sql`
- `onlyoffice_private_config.example.php`
- relevant tests under `tests\`
- any current planning or delivery documents that describe the external VPS.

Determine precisely:

1. what is already implemented in local code;
2. what is verified by tests;
3. what still depends on deploying ONLYOFFICE Document Server to the external VPS and therefore is not proven live;
4. whether employee files and online editing belong in Caesar CRM v1, a later CRM module, or a separately deployed HR file service;
5. the recommended boundary between CRM authentication/authorization, private source downloads, callbacks, version history, file storage, and the external document server;
6. security and failure requirements: JWT, callback authentication, SSRF/download allow-listing, HR-only access, idempotent callback saves, concurrent edits, network interruption, version retention, restore semantics, audit trail, backups, rollback, monitoring, and resource limits;
7. the minimum safe VPS deployment and acceptance checklist, without performing deployment or changing the VPS.

Treat source code, tests, and deployment as three different states. Never describe ONLYOFFICE as deployed or operational unless live evidence proves it.

## Required output

Return one English report with these sections:

1. Executive recommendation.
2. Verified legacy behavior by module.
3. Recommended answers to every open question, in dependency order.
4. ONLYOFFICE: implemented, tested, not deployed, and recommended CRM scope.
5. Must-fix risks or contradictions in current Caesar CRM planning.
6. Owner decisions, each with your recommended default.
7. Items that may safely be deferred from v1.
8. Exact remaining steps before the explicit phrase `ابدؤوا البرمجة`.
9. Evidence appendix with file paths and line numbers.

Keep the report decision-oriented and avoid repeating already accepted background. Stop after the report and wait for Codex and owner review.
