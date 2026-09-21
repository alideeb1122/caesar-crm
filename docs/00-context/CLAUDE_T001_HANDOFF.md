# Claude Handoff — T-001

Task: `T-001` — full review, correction and development of the Caesar CRM plan
Phase: Planning and documentation only
Owner during this round: Claude
Date: 2026-09-10
Status on completion: awaiting Codex review and owner decisions

**No application code was written. No database was created or modified. Laravel was not installed. No hosting, DNS, Cloudflare or Cron configuration was touched. Nothing was committed or pushed. The implementation gate remains closed.**

The three reference systems `D:\visa`, `D:\RES` and `D:\دوام` were opened read-only. Nothing in them was modified.

---

## ملخص بالعربية لصاحب المشروع

راجعتُ خطة المشروع كاملة، ثم قرأتُ الأنظمة الثلاثة الحالية قراءةً فقط: مخططات قواعد بياناتها وكودها ووثائق مجالها. الخطة سليمة في اتجاهها العام، والقرارات المعتمدة الاثنان والثلاثون متسقة مع بعضها في معظمها. المشكلة ليست في القرارات المتخذة بل في **ثلاث نقاط أساس لم يُتخذ فيها قرار أصلاً**، وكل تفصيل لاحق يفترض أنها محسومة:

1. **هل يُنقل السجل من موظف إلى آخر؟** قررنا أن «الموظف يرى سجلاته فقط»، والتعريف الأساسي موجود فعلاً في `CONTEXT.md`: سجلاته هي التي أنشأها، والنظامان الحاليان يتفقان مع ذلك. المفتوح أضيق: نظام الفيزا يسجل «موظفاً مستلماً» لا يرى الطلب اليوم — فهل نبقي هذا المفهوم؟ وهل يُنقل طلب أو تذكرة من موظف إلى آخر في العمل الفعلي؟ لم أجد في الأنظمة الثلاثة ما يدل على ذلك. إن كان الجواب «لا» فالتصميم يصبح أبسط بلا أي كلفة.
2. **كيف نجمع العملات؟** وعدنا الـOwner بلوحة مالية شاملة، والنظامان يقبلان خمس عملات ولا يوجد فيهما سعر صرف ولا عملة أساس. المحجوب تحديداً هو **الرقم الواحد المجمّع للشركة**؛ أما التقارير المفصولة حسب العملة فتعمل اليوم. والأهم: نظام الفيزا الحالي يجمع مبالغ بعملات مختلفة في رقم واحد، وهو رقم بلا معنى ويجب ألا يتكرر في CRM.
3. **كيف يسجل الموظف حضوره؟** نظام الدوام الحالي يدخل برمز الموظف بلا كلمة مرور، وواجهة تطبيق الجوال تفعل الشيء نفسه وتمنح رمز وصول صالحاً لأيام. أي أن معرفة رمز موظف واحد تكفي لوصول مستمر. ويوجد تطبيق أندرويد يستخدمه الموظفون لا تذكره الخطة إطلاقاً؛ إن أطلقنا CRM بلا هذه القناة فسيبقى نظام الدوام القديم عاملاً.

أضفتُ إلى الخطة مجموعة قرارات أساس جديدة قبل تدفق الفيزا، ووثّقتُ قواعد العمل الحقيقية المستخرجة من الأنظمة الثلاثة بالأدلة، وأعددتُ ترتيباً للجلسات القادمة. كما صحّحتُ خللاً في البوابة كان يشترط اختبار استعادة قبل بدء البرمجة بينما لا يمكن تنفيذ هذا الاختبار قبل وجود التطبيق، وأضفتُ وحدة الدوام إلى خطة التنفيذ بعد أن كانت ساقطة منها.

**لم أغيّر أي قرار معتمد**؛ ما أراه يحتاج تغييراً سجّلته كمقترح في القسم الثامن أدناه ليقرره حضرتك.

طلبتُ أيضاً من Codex مراجعة نتائجي مراجعةً مضادة بصلاحية قراءة فقط. اعترض على نقطتين كنتُ قد بالغتُ فيهما فصحّحتُهما، وأضاف ست ملاحظات صحيحة تحققتُ منها بنفسي وعالجتُها. التفصيل في القسم 15.1.

الأسئلة التي أحتاج جوابك عليها مرقّمة في القسم السادس عشر، مرتبة بحسب ما يعطّل بدء البرمجة.

---

## 1. Executive summary

1. The plan's direction is sound. The three-system read confirmed the two most important decisions already taken: **D-019** (employees must not inherit the legacy visa system's wide search visibility) and **D-027** (finance notification belongs in an outbox, not in the save request). Both are validated by evidence, not just reasoning.
2. **Three foundational decisions were never taken, and every later detail silently assumes them**: record ownership, currency aggregation, and authentication. They are now a new group `0` at the head of the gate.
3. **Record ownership needs a narrow decision, not a definition.** `CONTEXT.md` already defines an employee's records as the ones they created, and both legacy systems agree with it in practice. What is open is smaller: what authority the visa system's separate assignee field carries, and whether a record is ever transferred between employees — for which no evidence was found. The recommendation is now the simpler creator-only model.
4. **A single company-wide financial total is not currently definable.** D-021, D-024 and D-025 promise aggregated financial reporting across five currencies with no base currency and no rate source. Per-currency reports and non-financial indicators are not blocked. Separately, the visa system already sums across currencies without grouping — a live anti-pattern the CRM must forbid explicitly.
5. **A whole live subsystem is missing from the v1 scope**: the attendance system has a native Android app, a token API, idempotent attendance commands and Web Push. The CRM scope, gate and data model mention none of it.
6. **Attendance business rules are undocumented and non-obvious**: the workday starts at 06:00 rather than midnight, open sessions are dropped after 36 hours, overtime requires prior first-shift activity, and periodic checkpoints fire every 4 minutes with a mandatory note. Any CRM attendance report that ignores these will disagree with today's numbers.
7. **The load estimate measures the wrong thing.** Sizing was done on 20–50 tickets/day. If attendance checkpoints are carried over, they become by far the largest daily write source, and they pressure IOPS and concurrent entry processes rather than storage.
8. **Legacy documentation is not reliable where source disagrees**: the reservations schema file omits two tables that exist in production, one of which is created at runtime; the ground-transfer arrival-confirmation step has been removed; two visa statuses are dead enum values no code path ever writes.
9. **Security findings in the legacy systems are serious but out of scope to fix here**: attendance authenticates on employee code with no password — and the mobile API does the same while issuing a multi-day bearer token; secrets sit in working trees; the visa employee search returns other employees' customers and passport numbers. All reported, none touched.
10. **The plan also contained a circular gate**: a restore test was required before implementation, scheduled after implementation, and specified in terms of an application that does not exist. Now separated into an approved procedure before, and a full drill before launch.
11. **Delegation readiness: dispatch is forbidden.** Two of the five preconditions cannot be satisfied in a repository with no application. A read-only second-opinion dispatch was run instead; it corrected two of my overstatements and contributed six findings — see section 15.1.

## 2. Files and systems reviewed

### Caesar CRM planning repository — read in full

`README.md`, `AGENTS.md`, `CLAUDE.md`, `CONTEXT.md`,
`docs/00-context/`: `PROJECT_STATE.md`, `DECISIONS.md`, `COLLABORATION.md`, `TASK_BOARD.md`, `CLAUDE_REVIEW_PROMPT_T001.md`,
`docs/01-planning/`: `REQUIREMENTS.md`, `ROLES_PERMISSIONS.md`, `PRE_IMPLEMENTATION_GATE.md`, `CROSS_CUTTING_DISCUSSIONS.md`, `EXISTING_WORKFLOW_DISCOVERY.md`, `HOSTING_DISCOVERY.md`, `ROADMAP.md`, `BACKLOG.md`,
`docs/02-architecture/`: `ARCHITECTURE.md`, `DATA_MODEL.md`, `DATABASE_STRATEGY.md`, `adr/0001`–`adr/0004`, `adr/README.md`.

`docs/03-delivery/CHANGELOG.md` and `VERIFICATION.md` were listed but not read line by line — they record execution history for a system that has not been executed yet, and nothing in this round depended on them.

### Reference systems — read-only

| System | What was read |
|---|---|
| `D:\visa` | `docs/visa_schema.sql` in full; `docs/DOMAIN.md`; ADRs 0003, 0004, 0006, 0007; `docs/patch_add_land_transport_fields.sql`; `.htaccess`; ownership filters in `employee/*.php`; page inventory of `employee/` and `admin/` |
| `D:\RES` | `database/schema.sql` in full; `database/customer_profile_columns_migration.sql`; file inventory of `reservations_upload_pack/`; ground-transfer insert and arrival-confirmation code; ticket correction persistence; `uploads/.htaccess` |
| `D:\دوام` | `PRODUCT.md`; `attendance_reliability_schema.sql`; `mobile_api_schema.sql`; `attendance-state.php`; attendance/checkpoint/leave rules; `index.php` authentication; `manage-employees.php`; full table inventory derived from source |

Detailed evidence with file paths and line numbers: `docs/01-planning/LEGACY_EVIDENCE_T001.md`.

## 3. Files changed

All within the paths T-001 authorises. Nothing outside them.

### Created

| File | Why |
|---|---|
| `docs/01-planning/LEGACY_EVIDENCE_T001.md` | The evidence layer. Every claim in this handoff traces to it. Previously the plan's only record of the legacy systems was a narrative summary with no citations, so nothing in it could be checked. |
| `docs/01-planning/PLANNING_BACKLOG_T001.md` | Dependency-ordered planning backlog, `P-01`…`P-17`, each with output, dependencies, and the cost of deferring it. The gate listed topics but not their order, so any of them could be picked first. |
| `docs/02-architecture/adr/0005-record-ownership-and-visibility.md` | Proposal, status `مقترح`. The ownership question is architectural and irreversible-ish; it deserves an ADR rather than a bullet. |
| `docs/02-architecture/adr/0006-money-and-currency-model.md` | Proposal, status `مقترح`. Includes a deliberately simpler alternative (no conversion at all) because it may be the right answer. |

### Modified — necessary corrections

| File | Change |
|---|---|
| `docs/01-planning/EXISTING_WORKFLOW_DISCOVERY.md` | Added a corrections table `C-1`…`C-9` where the source contradicts what the file states. Original text left in place so the delta stays visible. |
| `docs/01-planning/PRE_IMPLEMENTATION_GATE.md` | Added group `0` (foundation decisions) ahead of the visa flow; added missing items to groups 1, 2, 3, 5, 11; rewrote "current status" — the next step is no longer the visa flow. |
| `docs/01-planning/REQUIREMENTS.md` | Added "gaps found in T-001" (10 items) and proposed non-functional requirements. No approved requirement was altered. |
| `docs/01-planning/ROLES_PERMISSIONS.md` | Added a permission matrix skeleton with `؟` for every unanswered cell, seven questions the owner must answer, and a binding rule that every denied cell needs a rejection test. |
| `docs/01-planning/HOSTING_DISCOVERY.md` | Added sections 7.1 and 7.2 correcting the load estimate for attendance write volume and mobile channel impact. |
| `docs/02-architecture/DATA_MODEL.md` | Added the entities observed in the legacy systems that had no counterpart in the candidate list; added three more pre-design questions; added nine proposed integrity rules. |
| `docs/02-architecture/ARCHITECTURE.md` | Added an identity/authentication section and an explicit core-vs-module boundary with one binding rule, so D-008's "extensible core" becomes testable. |

### Modified — improvements, not corrections

| File | Change |
|---|---|
| `docs/01-planning/CROSS_CUTTING_DISCUSSIONS.md` | Added section 8.1: the CI/CD detail D-030 explicitly deferred to Claude — Git platform comparison, three cPanel deployment options ranked, atomic release layout, blocking checks, branch protection, rollback, and four owner questions. |
| `docs/01-planning/BACKLOG.md` | Added the T-001 items with pointers to the ordered backlog. |
| `docs/01-planning/ROADMAP.md` | Phase 1 now begins with the foundation decisions. |
| `docs/02-architecture/adr/README.md` | Registered the two proposals under a separate "awaiting owner decision" heading so they are not mistaken for approved ADRs. |
| `docs/00-context/TASK_BOARD.md` | T-001 status only, as authorised. |

## 4. Confirmed requirements

Confirmed by evidence in the source, not merely restated:

1. **v1 scope is visa, reservations, attendance** — all three exist as working systems with extractable rules.
2. **Attendance is genuinely cross-departmental** — the attendance system is the only one with a `departments` table, and it already spans every employee regardless of department. D-012 matches reality.
3. **Employee narrow visibility (D-019) is correct and necessary** — the legacy visa employee search builds its query with no ownership filter, exposing every customer name and passport number to every employee. This is the strongest confirmed finding in the round.
4. **Outbox for finance (D-027) is correct** — the visa system already documents why sending inside the approval transaction was rejected, and the reservations system demonstrates the failure mode by doing it that way.
5. **No central customer record (D-021) is consistent with the source** — neither system has one; customer data is per-record in both.
6. **Land transport belongs with reservations (D-025)** — it has its own table, its own lifecycle and its own finance recipient there.
7. **Corrections as versions** — the visa system keeps numbered correction versions with before/after snapshots. This is a mature pattern worth carrying over verbatim.
8. **Duplicate prevention as a first-class key** — submission keys, event ids and mobile command ids all exist in the legacy systems for exactly this reason.
9. **Multi-attachment with checksum and soft delete** — already the visa pattern; the CRM decision matches.
10. **No WebSockets needed (D-013)** — nothing in the observed workflows requires push-to-browser, with one caveat: the attendance system does use Web Push today for announcements and shift reminders.

## 5. Assumptions discovered

Assumptions the plan makes without stating them:

| # | Unstated assumption | Why it is not safe |
|---|---|---|
| A-1 | The assignee field on a visa request carries some authority | It grants no visibility at all today; and no transfer path exists in either system |
| A-2 | Financial figures can be summed into one company total | Five currencies, no rate source anywhere; and the visa system already sums across currencies wrongly |
| A-3 | Attendance is a web-only activity | A native mobile app and token API exist today |
| A-4 | "Finance" is one recipient | Reservations has a separate ground-transport finance recipient |
| A-5 | Attendance day equals calendar day | It starts at 06:00 |
| A-6 | Load equals ticket volume | Attendance writes dominate when checkpoints are on |
| A-7 | Legacy schema files describe the legacy databases | Two production tables are absent from the reservations schema file |
| A-8 | Employees are the same people across systems | Three identity stores, two code formats, no shared key |
| A-9 | Naming HR announcements and files in a permission means they are designed | They appear as a permission in three documents and as a module in none |
| A-13 | A past report stays reproducible if the FX rate is fixed | Employee transfers, role changes and department renames break it just as effectively |
| A-14 | A restore test can be a precondition for writing code | Its own verification procedure requires the application to exist |
| A-10 | Status transitions are direct | In visa, status changes only through an approved change request |
| A-11 | Change-request approval happens inside the app | Today it happens through an expiring signed link sent by email |
| A-12 | The attachment type narrowing is deliberate | Reservations accepts Office/CSV/TXT today; D-023 does not |

## 6. Contradictions or gaps

### Internal to the CRM plan

| # | Severity | Contradiction |
|---|---|---|
| X-1 | Important | Announcements and HR files appear as an HR *permission* in `REQUIREMENTS.md`, `ROLES_PERMISSIONS.md` and the gate, and as a *designed module* in none of the scope list, roadmap or data model. The legacy equivalent is a full subsystem with folders, versions and collaborative editing — this is the largest unannounced scope risk in the plan. |
| X-2 | Critical | D-021/D-024/D-025 promise aggregated financial reporting; no document defines a currency model. |
| X-3 | Important | D-019's visibility rule does not say what authority the visa assignee field carries, nor whether records transfer. (Downgraded from Critical after verification — the base definition does exist in `CONTEXT.md`.) |
| X-4 | Important | `DATABASE_STRATEGY.md` proposes indexes starting `(created_by, …)`, which is correct under the recommended model but would need revisiting if a separate owner column is adopted. |
| X-5 | Minor | `PROJECT_STATE.md` lists "start discussing the visa flow" as the next step; the gate's own ordering now puts foundation decisions first. Resolved in the gate; `PROJECT_STATE.md` is outside my write scope — see section 8. |
| X-6 | Important | **Circular dependency**: the gate required a restore test before implementation, `ROADMAP.md` schedules it inside Phase 2 which starts after the gate, and `DATABASE_STRATEGY.md` verifies restores by logging in and opening requests, tickets and attachments. Fixed in the gate and roadmap by splitting approval from execution. |
| X-7 | Important | `ROADMAP.md` Phase 3 listed visa, tickets and land transport but no attendance module, despite D-012 putting attendance in v1. Fixed. |
| X-8 | Minor | `DATA_MODEL.md` stated the database engine still awaited verification while D-026 and `DATABASE_STRATEGY.md` record MariaDB 10.11.18 as verified and approved. Fixed. |

### Between the CRM plan and the legacy source

Recorded as `C-1`…`C-9` in `EXISTING_WORKFLOW_DISCOVERY.md`. The four with real design consequences:

- Ground transfer has no arrival-confirmation step any more; the plan should not rebuild one.
- Two visa statuses are dead; the state matrix has six live states, not eight.
- Attendance checkpoints are a hardcoded 4-minute interval, not a configurable setting.
- Attendance login has no password at all.

### Internal to the legacy systems — reported, not fixed

`L-1`…`L-4` in `LEGACY_EVIDENCE_T001.md` section 9. These belong to the owners of those systems.

## 7. Recommended corrections

| ID | Severity | Evidence | Problem | Proposed change | Effect |
|---|---|---|---|---|---|
| R-01 | Important | Legacy evidence §2 | Assignee authority and record transfer unresolved | Adopt ADR-0005's recommended creator-only model unless transfers are confirmed as real | Unblocks the permission matrix; costs nothing if creator-only |
| R-02 | Critical | Legacy evidence §7 | No currency model, plus a live cross-currency summation anti-pattern | Adopt ADR-0006 or its no-conversion alternative, and forbid ungrouped summation explicitly | Makes the company-wide total definable, or honestly drops it |
| R-03 | Critical | `دوام/index.php` | Auth model unresolved | Decide authentication explicitly, and warn that attendance UX changes | Prevents inheriting a passwordless login |
| R-04 | Important | Legacy evidence §4 | Mobile attendance channel absent from scope | Decide in or out before design | Prevents the old system surviving launch |
| R-05 | Important | X-1 | Announcements/HR files exist as a permission but not as a module | Either design them as a v1 module, or defer them and remove them from HR's permission text | Removes the plan's largest unannounced scope risk |
| R-06 | Important | Legacy evidence §4 | Attendance rules undocumented | Record workday start, 36h cap, overtime precondition, checkpoint interval, leave rules | CRM numbers will match today's numbers |
| R-07 | Important | Hosting §7.1 | Load model wrong | Recompute peak write rate including attendance | Load test measures the real bottleneck |
| R-08 | Important | Legacy evidence §5 | No rejection tests planned | Every denied permission cell gets a test proving refusal without disclosure | Permissions become verifiable |
| R-09 | Important | Legacy evidence §3 | Reservations financial exclusivity rule is app-level only | Enforce it as a database constraint | Bad rows cannot enter from any path |
| R-10 | Improvement | Legacy evidence §3 | Runtime table creation observed | Ban it explicitly; all schema from migrations | Schema file stays truthful |
| R-11 | Improvement | Legacy evidence §3 | Free-text names running parallel to a key | Keys always; a declared, bounded text escape hatch only where no entity exists — the visa system's controlled-supplier-plus-custom-name pattern is legitimate and must not be banned by accident | Reporting by supplier/employee becomes reliable without losing a real capability |
| R-15 | Important | X-6 | Restore test was a circular precondition | Split "approve the procedure and prove the host can do it" (gate) from "run the full drill" (Phase 2, pre-launch) | The gate becomes closable |
| R-16 | Important | X-7 | Attendance missing from the implementation roadmap | Add the attendance module to Phase 3 | v1 scope and the build plan agree |
| R-17 | Important | Requirements, non-functional | Report reproducibility under-specified | Require effective-dated organisational attribution or stored report snapshots, and decide whether corrections restate past periods | Past reports stop silently changing when an employee moves department |
| R-12 | Improvement | CI/CD §8.1 | File-count limit vs. per-release directories | Cap retained releases and prune automatically | Prevents exhausting the 200,000-file account limit |
| R-13 | Improvement | Legacy evidence §2 | Change-request approval by emailed signed link not addressed | Decide whether to keep, replace, or drop | Avoids discovering a workflow dependency during build |
| R-14 | Improvement | Legacy evidence §6 | Attachment types narrowed vs. today | Confirm the narrowing is intentional | Avoids blocking a file type the reservations team uses daily |

## 8. Proposed decision changes — not applied

`DECISIONS.md` was not touched. These are proposals for the owner; Codex applies whatever is approved.

| # | Decision | Proposed change | Reason | Impact if approved |
|---|---|---|---|---|
| CP-1 | D-019 | Add whether the assignee concept survives, and whether records transfer between employees | The base definition exists in `CONTEXT.md`; these two points do not, and the permission matrix cannot be finished without them | Small if transfers do not happen; a new column, screen and visibility state if they do |
| CP-2 | D-021, D-024, D-025 | Either add a currency model, or amend the wording from "aggregated" to "aggregated per currency" | Aggregation across currencies has no defined meaning today | Either a new subsystem, or a materially smaller v1 |
| CP-3 | D-012 | State the channel: is attendance web-only in v1, or does the mobile channel carry over | The decision covers scope but not access channel | Determines whether the old attendance system can be retired |
| CP-4 | D-020 | Clarify whether HR's announcements and internal files are in v1 or deferred | Currently in scope in one document and absent from three others | Adds or removes a module |
| CP-5 | D-023 | Confirm the attachment type narrowing is intentional | Reservations accepts Office/CSV/TXT today | An operational habit either continues or stops |
| CP-6 | D-025 | Note that visa carries its own transport fields, and decide their fate | The decision assigned land transport to reservations without addressing them | Small, but leaves orphaned fields otherwise |

**None of these is a disagreement with the owner's judgment.** Each is a place where the decision as recorded does not yet contain enough to build from.

## 9. Security and privacy risks

### For the CRM being designed

1. **Permission bypass through unscoped queries.** The exact failure exists in production today: the visa employee search applies no ownership filter. Mitigation: rejection tests are mandatory, not optional.
2. **Passport numbers are the most sensitive field in the system.** They exist in visa records, not in reservations. Do not propagate them into modules that do not need them. `DATABASE_STRATEGY.md` already proposes application-level encryption with a separate lookup hash — keep it.
3. **Attachments must not be web-reachable.** Both legacy systems get this right in different ways; the stronger pattern (deny direct access, serve through a role-checked script) is the visa one.
4. **Notification content is a disclosure surface.** Finance notifications carry customer and financial data by email. Decide what may appear in an email body versus what requires logging in.
5. **Audit log is a privacy record too.** Before/after snapshots of corrections contain personal data. Retention and access to the audit log need their own rule.
6. **A mobile channel, if adopted, needs its own auth path.** Central origin-header CSRF checking — the pattern that works well for the web app — rejects any client that does not send the header. That is a correct default, but it means an API needs a designed authentication path, never an exemption from the check.
7. **Cloudflare must not cache authenticated responses.** Already covered by ADR-0004; called out because it is the single most damaging misconfiguration available in this stack.

### Observed in the legacy systems — for the owner's awareness, not fixed here

1. **Attendance has no password.** `دوام/index.php` authenticates on employee code alone; codes are sequential and guessable. HR screens are reachable the same way. This is the most serious finding of the round.
2. **Secrets in working trees.** `دوام/config.php` contains a plaintext database password and a VAPID private key. No value was copied into any project file. Treat both as compromised and rotate them under a separate task belonging to that system's owner.
3. **Credential files.** `RES/team_credentials.csv`, `RES/employee_login_credentials.pdf` and `.html`, `visa/docs/LOGIN_CREDENTIALS.txt`.
4. **Cross-employee data exposure** via the visa search page described above.

These are outside CRM's write scope and were not modified. They matter here for one reason: **if CRM ever imports employees or data from these systems, it inherits whatever those credentials have already exposed.**

## 10. Database and data-integrity risks

1. **Index design is blocked on the ownership decision.** Every composite index in `DATABASE_STRATEGY.md` starting with `created_by` presupposes an answer to R-01. If ownership becomes a separate column, most list queries need a different leading column, and both indexes are likely required.
2. **Generated columns hide a currency assumption.** Both legacy systems compute profit as a stored generated column. That is correct within one currency and silently wrong the moment two are summed.
3. **Attendance aggregates must stay derived.** Hours are computed from an append-only movement log today. Storing them as columns creates two sources of truth that will diverge.
4. **`work_date` must be an explicit stored column.** It cannot be derived from `created_at` if the workday starts at 06:00, and it must be indexable.
5. **UTC storage versus local-time legacy.** The CRM decision to store UTC is right, but every comparison against legacy figures needs a conscious conversion, and the attendance day boundary is defined in Damascus time, not UTC.
6. **Runtime-created tables are a schema-drift generator.** Observed in reservations; must be banned outright.
7. **Free-text foreign entities.** Supplier and employee names stored as text make grouped reporting unreliable. Already visible in the reservations system.
8. **Financial exclusivity as an application-only check.** The reservations `CHECK` constraint is the good pattern; the rule must live in the database.
9. **Expand/contract migrations are already an approved requirement** — keep them, and never ship expand and contract in the same release.
10. **No hard deletes for work records** — already decided; extend the same rule to attachments (soft delete with remover and timestamp).

## 11. Hosting and deployment risks

1. **The file-count limit is the binding constraint, not disk.** 200,000 files, ~56% used. Per-release directories plus Laravel's dependency tree consume files quickly. Release pruning is a design requirement, not an operational nicety.
2. **`upload_max_filesize` is 2M today versus a 10MB application limit.** Must be raised on the CRM domain only. Home-directory PHP settings must not be touched — they affect the live systems.
3. **`memory_limit` is 128M.** Probably adequate; 256M should be evaluated for the CRM domain after real testing.
4. **20 entry processes is a concurrency ceiling, not a user count.** Attendance check-in bursts in the morning are the realistic peak, not ticket entry.
5. **SSH availability is unverified**, and it determines which deployment option is viable. FTP deployment must be excluded regardless.
6. **Staging on the same account shares the resource limits with production.** A load test against staging is therefore a load test against production's ceiling. Either accept and schedule it carefully, or host staging elsewhere.
7. **Softaculous Laravel install is not evidence of a working toolchain** — it says nothing about Composer, Artisan, queue execution or the extensions the app needs.
8. **Laravel version is still unresolved** pending PHP 8.4 verification on the CRM domain and terminal.
9. **Cron minimum interval is unknown**, and the queue design depends on it. If the minimum is longer than expected, notification latency changes and the design must acknowledge it.
10. **Cloudflare nameserver change is the highest-blast-radius action in the plan.** ADR-0004 already forbids it before a full DNS and mail inventory. Keep that absolutely.

## 12. Backup and disaster-recovery gaps

1. **RPO of one hour requires hourly logical dumps**, which requires `mysqldump` reachable from cron at a supported interval. Neither is verified.
2. **Attachments need their own hourly incremental**, or the effective RPO for files is whatever the provider's schedule is, not one hour.
3. **JetBackup schedule, retention and storage location are unknown.** A provider backup stored on the same account is not an off-server backup.
4. **No restore has ever been tested.** The strategy already says an untested backup is not a plan; this remains open and is the single most valuable operational item to close early.
5. **Secrets are not in the backup scope.** A database and attachments restore without the environment file restores a system that cannot start. The strategy mentions encrypted separate storage — this needs an actual documented procedure.
6. **RTO of four hours is an untested claim.** It must be measured during the first restore drill, on a host resembling production.
7. **The `RPO = 0` planned-migration target is a different guarantee from the one-hour RPO**, and the documents are already careful about this. Keep the two separate in every conversation — conflating them will produce a promise nobody can keep.
8. **No retention rule yet for the audit log and correction snapshots**, which are the records most likely to be needed long after the fact.

## 13. Testing and load-testing requirements

**Functional**

- Business rules per module: state transitions and who owns each; financial calculation per state; the refund/sale exclusivity rule; attachment count and size and type limits; duplicate-submission prevention.
- Attendance: workday boundary crossing (a movement at 05:59 versus 06:01), the 36-hour open-session cap, overtime without prior first-shift activity, repeated identical requests producing one movement, leave requested less than 24 hours ahead, two leave requests for the same date.

**Permissions — the non-negotiable set**

- One test per `نعم` cell proving the action succeeds.
- **One test per `لا` cell proving the action is refused and does not reveal whether the record exists.**
- Cross-department access attempts for every role.
- Direct-URL access to a record the user does not own.
- Direct access to an attachment file path.

**Integration**

- Finance notification: success, transient failure with retry, permanent failure surfacing in a follow-up list, and a retry that does not create a second event.
- Multiple finance recipients per event type, including the separate ground-transport recipient.
- Email in a sandbox or fake transport, never against real recipients.

**Load — corrected**

- Ten concurrent users on real screens, as already planned.
- **Plus** attendance write volume at morning peak, and checkpoint writes at whatever interval is approved. This is the dominant write source and the current scenario omits it entirely.
- Measure IOPS and entry-process pressure, not just response time.
- Never against production.

**Resilience**

- Ten files at 10MB each; one file failing mid-upload; the request aborted mid-save; verification that no partial record survives and no orphan file remains.
- Restore drill: database plus attachments plus environment, timed against the four-hour RTO, verified by record counts, login, sample records and attachment checksums.

**Acceptance**

- One real representative each for employee, department head, HR and Owner, against written scenarios, before launch.

## 14. AI and external API integration considerations

**Position: both stay out of v1.** Nothing in the review changed that, and the review added reasons to hold the line.

**AI report analysis**

- The existing recommendation is right: figures and charts are computed deterministically from the database, and AI interprets the result. Keep that boundary absolute.
- New constraint from this round: **AI cannot interpret aggregated financials until the currency model exists.** Feeding it sums of mixed currencies produces confident, wrong narrative.
- Second new constraint: **what is sent must be scoped by the requesting user's permissions**, which means it cannot be designed before the permission matrix exists.
- Practical recommendation: defer until reports are stable and verified for at least one full reporting cycle. An AI layer over unstable numbers manufactures false confidence.

**Airline platform API**

- Cannot be designed at all: the platform is unnamed and no documentation, sandbox or authentication model is available.
- The existing adapter-plus-outbox proposal is architecturally sound; keep it as a shape, not a plan.
- New constraint from this round: **the central origin-header CSRF pattern rejects any client that does not send the header.** A webhook receiver therefore needs a designed authenticated endpoint from the start, not an exemption carved out of the CSRF check. The visa system's own ADR-0006 says exactly this.
- Matching key must be decided before anything else: ticket number, PNR, or an agreed reference. Reservations stores a PNR already, which is the natural candidate.
- Idempotency, retry, a failure queue and periodic reconciliation are all required, and all of them presuppose the outbox pattern that v1 is already adopting — which is a good reason to build the outbox properly now.

## 15. Delegation-readiness result

**Implementation dispatch to Codex: forbidden. Not attempted.**

| # | Precondition | Status |
|---|---|---|
| 1 | Validation completed | Not applicable — no work package exists |
| 2 | Implementation approved | **FAILS** — the pre-implementation gate is open and the owner has not said `ابدؤوا البرمجة` |
| 3 | Repository clean | Passed at session start (`git status --porcelain` empty) |
| 4 | Sandbox healthy | Not checked — pointless while 2 and 5 fail |
| 5 | Baseline tests green | **FAILS** — there is no application, no test suite, and no gate command to run |

Two hard failures. Per the delegation gate, one is enough. No implementation brief was written and none was sent.

**Read-only second opinion: dispatched.** The session's instructions permit a read-only dispatch when fully supported and its preconditions hold. Read-only dispatches require no write pre-flight; the `codex` CLI is installed (`codex-cli 0.154.0`) and the repository is clean. A brief containing thirteen of this round's findings was sent with explicit forbidden-actions rules and a requirement to cite evidence and mark each finding CONFIRMED, REFUTED or UNVERIFIED. Result in section 15.1.

**Environment note:** the CLI's presence says nothing about the implementation gate. When the gate does open, preconditions 3, 4 and 5 must all be re-established at that moment — a clean tree now is not a clean tree then.

### 15.1 Second-opinion outcome

The dispatch completed. `result.json` reports `status: completed`, `sandbox: read-only`, no read-only violation, and a `touchedFiles` list identical to my own changes — **Codex wrote nothing**, as instructed. Its report is a claim, so every verdict below was re-verified against the source myself before being accepted or rejected.

**Verdicts I accepted, after verifying them in the source**

| Its verdict | What I verified | What I changed |
|---|---|---|
| F1 overstated | `CONTEXT.md` already defines an employee's records as ones they created, and **both** legacy systems filter on the creator (`employee/dashboard.php`, `employee/my_tickets.php`). The visa detail page does enforce ownership (`admin/request_details.php:53`). | Reframed. The gap is not "ownership is undefined" — it is narrower: what authority the assignee field carries, and whether record transfer happens at all. ADR-0005 rewritten; its recommendation is now the **simpler** creator-only model, with the transfer model as a conditional. Severity dropped from Critical to Important. |
| F2 impact overstated | Reservations produces useful per-currency reports today. Only a single cross-currency total is blocked. | Narrowed in ADR-0006, `REQUIREMENTS.md` and the evidence file. |
| F2 missed a precedent | **Verified and it is worse than I reported**: the visa system sums `sale_amount`, `cost_amount` and `profit_amount` with no `GROUP BY currency` in both the cron report and the employee dashboard. That produces one number mixing USD, JOD and SYP. | Recorded as a pattern the CRM must explicitly forbid. |
| F3 understated | **Verified**: `api/mobile/v1/login.php` accepts `employee_code` alone and issues a bearer token valid for days. The mobile channel is worse than the web one, not equivalent. | Evidence file updated. |
| F4 wording | "Committed" was not established. My documents said "in the working tree", which is accurate. | No change needed. |
| F5 scope | **Verified**: the leak is at search-result level; the detail page enforces ownership. The search result still exposes customer names and passport numbers, so the finding stands — but the precise lesson is that list queries need the permission check, not just detail pages. | Qualified in the evidence file and added as a rule in ADR-0005. |
| ADR-0005 overreached | True on both counts: it asserted transfer was a real requirement and then admitted it needed confirming, and it asserted performance attribution to the creator without evidence. | Both removed. Attribution is now an explicit owner decision recorded per report. |
| ADR-0006 defects | True on all three: I wrote "four figures" where the two schemas contain five currencies; a rate fixed only at creation does not cover later corrections, which the visa correction tables prove happen; and letting a department head administer rates contradicts `ROLES_PERMISSIONS.md` keeping company-wide settings out of their scope. | All three corrected. |

**Its verdicts I reject**

F6, F7 and F8 were marked "REFUTED against the current plan" because the gate, hosting analysis and data model now cover mobile, attendance rules and checkpoint load. They cover them **because I added them in this round.** Codex reviewed the post-edit working tree and treated my own corrections as evidence that the findings were never gaps. That is circular, and the verdicts do not stand. It was right on one narrower point: I had not read the Android project itself, only the API and schema, so "native Android app" rests on the APKs and the Android Studio link rather than on inspected source. The evidence file already said this in its limitations section.

**New findings it contributed — all six verified and acted on**

1. **Circular gate dependency (high).** The gate required a restore test before implementation; `ROADMAP.md` schedules that test inside Phase 2, which only starts after the gate passes; and `DATABASE_STRATEGY.md`'s restore verification requires working login, requests, tickets and attachments — none of which exist pre-implementation. **Fixed**: the gate now requires an approved procedure, proof the hosting can do it, and a limited technical restore; the full application-level drill moves to Phase 2 before launch.
2. **Historical-report reproducibility is under-specified beyond currency (high).** I required that a past report always returns the same figures, but employee transfers, role changes and department renames break that just as effectively as an FX rate does. **Fixed**: the requirement now names effective-dated organisational attribution or stored report snapshots as the two options, plus a decision on whether corrections restate past periods.
3. **P-03 over-scoped identity matching into a v1 blocker (medium-high).** D-009 and D-011 make the legacy systems references, not runtime dependencies. **Fixed**: cross-system employee matching now blocks only a future migration task, not CRM construction. CRM builds its employee list from scratch.
4. **My HR-files claim was overstated (medium).** Announcements and HR files *are* mentioned in `REQUIREMENTS.md` and in the gate's HR permissions item. **Fixed**: the contradiction is stated accurately now — they exist as a *permission* and are absent as a *designed module* from the scope list, roadmap and data model.
5. **`ROADMAP.md` Phase 3 omitted attendance entirely (medium)** despite D-012 putting it in v1. **Fixed.**
6. **Two data-model defects (medium).** My "no free text for a known entity" rule would have banned the visa system's deliberate controlled-supplier-plus-custom-name fallback, which is a legitimate escape hatch; and `DATA_MODEL.md` still said the database engine awaited verification when D-026 approved MariaDB 10.11.18. **Both fixed.**

**Net assessment.** The dispatch was worth running. It corrected two overstatements that would have sent T-002 into an over-engineered discussion, caught a circular gate dependency and a missing v1 module, and found a legacy anti-pattern I had not looked for. Its three "refuted" verdicts are an artefact of reviewing a tree I had already fixed — a real limitation of dispatching a second opinion mid-round rather than before edits, and worth remembering next time.

## 16. Questions requiring owner decisions

Ordered by how much they block the start of coding.

**Blocking — nothing below them can be designed correctly first**

1. **Does a record ever move from one employee to another in real work?** No evidence of it was found in either system, and if the answer is "no" the design gets simpler at zero cost. Related: the visa system records a "receiving employee" who currently gets no visibility from it — should that person see or act on the record in CRM, or should the concept go?
2. **Currency:** do you want one combined company figure, which requires a base currency and an exchange rate you or a department head enters? Or do you prefer the reports stay split by currency, as they are today, with no conversion at all? The second is smaller, safer and matches current practice; the first is what the Owner dashboard currently implies.
3. **Authentication:** confirming a real password login for everyone means employees can no longer clock in by typing only their code. That is a daily habit change for every employee. Do you approve it, and do you want to announce it before launch?
4. **Mobile attendance:** employees have an Android app today. Does CRM v1 need to replace it, or do you accept that the current attendance system keeps running for mobile check-in after CRM launches?
5. **Announcements and HR files:** in v1 as a real module, or deferred? They are promised in HR's permissions and designed nowhere. The current system's version is substantial — folders, file versions, collaborative editing — so "in" is a significant addition to v1, not a small one.

**Also needed before the data model is final**

5a. **Report reproducibility:** when an employee moves department, should last month's report keep showing them under their old department, or move them? And when a record is corrected, does the original month's report change, or does the correction appear in the month it was made? Both answers must be the same for every report.

**Important — needed before the data model can be finalised**

6. **Department head user management:** create, disable and reset password only? Or also move an employee between departments and change their role?
7. **Does the department head see their department's attendance and approve its leave**, or does all leave stay with HR as it does today?
8. **Attendance checkpoints:** the current system asks for a note every four minutes. Do we carry that over as it is, change the interval, or drop it? It is the single largest driver of system load.
9. **Can an employee delete or cancel their own record, or is that the department head's alone?** (Permanent deletion is already excluded.)
10. **Attachment types:** reservations currently accepts Office, CSV and TXT files. The CRM decision allows images and PDF only. Is that narrowing deliberate?
11. **Change-request approval:** today a manager approves through an expiring link sent by email. Keep it, replace it with approval inside CRM, or both?
12. **Language:** does each employee choose their interface language, or is there one company default?

**Operational — can proceed in parallel, needed before launch**

13. **GitHub or GitLab?** And is external SSH available on the hosting account? The second answer decides how deployment reaches cPanel.
14. **Who approves a production release?**
15. **Staging:** on the same hosting account, accepting shared resource limits, or elsewhere?
16. **Owner dashboard indicators:** which ones? This is question 2 in `PROJECT_STATE.md` and still open. It cannot be answered before question 2 above.
17. **Hot standby and replication for sudden server failure** — needed, or is the planned-migration runbook enough?

## 17. Recommended next planning round

**T-002 — Foundation decisions.** One session, three decisions, nothing else.

Scope: questions 1, 2 and 3 above, closed in that order, with `P-01`, `P-02`, `P-03` from `PLANNING_BACKLOG_T001.md` as the working documents and ADR-0005 and ADR-0006 as the proposals on the table.

Why these three and nothing else: each of them changes the shape of every subsequent discussion. Discussing the visa flow before them means re-discussing it afterwards.

Deliberately excluded from T-002: the visa flow, the reservations flow, reports, screens, and the data model. They come next, and they will go faster once these three are settled.

**In parallel, requiring no decisions:** close the remaining hosting checks (`P-16`) — PHP 8.4 on the CRM domain and terminal, extensions, Artisan, shortest cron interval, `mysqldump`, JetBackup schedule and storage location. This is the fastest-closing item in the entire gate and unblocks the Laravel version choice and the backup runbook.

**Suggested owner-side action, outside CRM:** rotate the credentials identified in section 9 under a separate task belonging to those systems.

## 18. Ready-to-send English prompt for the next Claude round

```
You are the lead planner and architecture reviewer for the Caesar CRM project.

Project root: D:\caesar-crm
This is planning round T-002.

Use the Project Lifecycle skill in Continue Mode.

Read first, in this order:
1. D:\caesar-crm\CLAUDE.md
2. D:\caesar-crm\docs\00-context\PROJECT_STATE.md
3. D:\caesar-crm\docs\00-context\DECISIONS.md
4. D:\caesar-crm\docs\00-context\TASK_BOARD.md
5. D:\caesar-crm\docs\00-context\CLAUDE_T001_HANDOFF.md
6. D:\caesar-crm\docs\01-planning\PLANNING_BACKLOG_T001.md
7. D:\caesar-crm\docs\01-planning\LEGACY_EVIDENCE_T001.md
8. D:\caesar-crm\docs\02-architecture\adr\0005-record-ownership-and-visibility.md
9. D:\caesar-crm\docs\02-architecture\adr\0006-money-and-currency-model.md

Do not re-read the whole repository. T-001 already reviewed it, and its findings are
in the handoff. Re-read a planning file only when the task at hand needs it.

Scope of T-002 — three foundation decisions, in this order, and nothing else:

1. Record ownership and visibility (backlog item P-01, proposal ADR-0005).
   The base definition already exists in CONTEXT.md — an employee sees what they
   created — and both legacy systems agree with it. Do not reopen it.
   Produce: whether record transfer between employees actually happens (no evidence
   was found, so "no" is the default), what authority the visa system's separate
   assignee field should carry or whether the concept is dropped, and how each report
   attributes work to a person. ADR-0005 recommends the simpler creator-only model;
   test that recommendation, do not assume it.

2. Money and currency (backlog item P-02, proposal ADR-0006).
   Produce: either an approved conversion model with a base currency and a rate
   source, or an approved decision that reports stay split by currency with no
   aggregation. Present both to the owner as a real choice, not a formality.
   Either way, the decision must explicitly forbid summing amounts across currencies
   without grouping — the visa system does exactly that today in its cron report and
   employee dashboard, and the resulting figure is meaningless.

3. Authentication and unified employee identity (backlog item P-03).
   Produce: the login method, password and session policy, employee code format, and
   whether attendance check-in requires the same authentication as everything else.

Out of scope for T-002: the visa flow, the reservations flow, reports, screens, the
data model, CI/CD, and hosting. They follow, and they depend on these three.

Constraints, unchanged:
- Laravel is mandatory; pure PHP is prohibited.
- Do not write application code, create Laravel files, install packages, create or
  modify any database, or configure hosting, DNS, Cloudflare or cron.
- D:\visa, D:\RES and D:\دوام are read-only references. Never modify them.
- Do not change an approved decision in DECISIONS.md. Record any disagreement as a
  labelled change proposal in the handoff, with reason, impact and alternatives.
- Coding begins only after the pre-implementation gate is complete and the owner
  explicitly says: "ابدؤوا البرمجة".

Allowed writes:
- D:\caesar-crm\docs\01-planning\**
- D:\caesar-crm\docs\02-architecture\**
- D:\caesar-crm\docs\00-context\CLAUDE_T002_HANDOFF.md
- The T-002 status only, inside D:\caesar-crm\docs\00-context\TASK_BOARD.md

Do not modify DECISIONS.md, PROJECT_STATE.md or CHANGELOG.md. List proposed changes
to them in the handoff for Codex and the owner.

Before ending: write D:\caesar-crm\docs\00-context\CLAUDE_T002_HANDOFF.md using the
same section structure as CLAUDE_T001_HANDOFF.md, set T-002's status in the task
board, state plainly that no application code was written, and stop for review.

Note on T-001's open items: questions 4 through 17 in the T-001 handoff are real and
still open, but do not pull them into T-002. Answering them before the three
foundation decisions produces answers that have to be revisited.
```

## 19. Exact continuation instructions for a fresh Claude session

A session that has never seen this conversation can resume with no loss. Do this:

1. **Invoke `/project-lifecycle`.** It will detect Continue Mode from the presence of `CLAUDE.md`.
2. **Read the canonical files in the order `CLAUDE.md` specifies.** `CLAUDE.md` is the entry point and its rules override defaults.
3. **Read this handoff.** It is the complete record of round T-001. You do not need the conversation that produced it.
4. **Check `TASK_BOARD.md` for T-001's status.**
   - If it still reads `بانتظار مراجعة Codex`: the review has not happened. Do not start T-002. Report that T-001 is awaiting Codex and owner review, and stop.
   - If T-001 has been accepted and T-002 exists and is assigned to Claude: use the prompt in section 18.
   - If T-002 does not exist: the owner has not scheduled it. Do not create work for yourself; report and stop.
5. **Verify before trusting.** Confirm the files listed in section 3 exist, and confirm whether `DECISIONS.md` has grown past D-032 — if it has, some proposals in section 8 were approved and are no longer proposals. **`DECISIONS.md` is authoritative over this handoff wherever they disagree.**
6. **Do not re-review what T-001 reviewed.** The legacy systems were read and the evidence is in `LEGACY_EVIDENCE_T001.md` with citations. Re-open a legacy file only to check a specific claim, and only read-only.
7. **Know the standing prohibitions**: no application code, no database, no Laravel install, no package installation, no hosting or DNS or Cloudflare or cron configuration, no commits, no pushes, no modification of the three reference systems, and no silent change to an approved decision. The gate opens only when the owner says `ابدؤوا البرمجة`.
8. **If the owner asks for something that requires the gate to be open, say so plainly** and point at `PRE_IMPLEMENTATION_GATE.md` rather than starting.

### What is true as of the end of T-001

- No application code exists. No database exists. Laravel is not installed.
- Nothing was committed or pushed. The working tree contains the documentation changes listed in section 3 and nothing else.
- The three reference systems are untouched.
- The pre-implementation gate is closed, and group `0` at its head is new and entirely unanswered.
- Six proposed decision changes are waiting for the owner; none has been applied.
