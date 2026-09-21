# Claude Handoff — T-002

**Task**: `T-002` — Open-source reuse assessment for Caesar CRM
**Phase**: Planning and research only. No implementation.
**Owner of this round**: Claude
**Date**: 2026-09-11
**Prompt followed**: `CLAUDE_T002_PROMPT.md`
**Status on completion**: `بانتظار مراجعة Codex`

---

## ملخص بالعربية لصاحب المشروع

فحصت أربعة مشاريع CRM كاملة مفتوحة المصدر وأحد عشر حزمة Laravel، بمصادر رسمية بتاريخ 2026-09-11.

**النتيجة المختصرة**: لا نبني على CRM جاهز. نبني Caesar CRM على Laravel 13 مع حزم منتقاة للقدرات العامة.

**السبب الأهم في Krayin تحديداً** — وهو المرشح الأول الذي طلبتم فحصه — ثلاثة أسباب كل واحد منها كافٍ وحده:

1. **لا يعمل على خادمنا أصلاً.** يشترط المشروع رسمياً `MariaDB 11.4` أو أحدث، وخادمنا `MariaDB 10.11.18`. ويوصي بـ3 غيغابايت ذاكرة، وحسابنا سقفه 2 غيغابايت.
2. **يعارض ثلاثة قرارات اعتمدتموها.** نواته سجل عميل مركزي وقمع مبيعات (يعارض D-021)، وينقل السجلات بين الموظفين (يعارض D-033)، ويحمل عملة أساس وأسعار صرف (يعارض D-034). اعتماده يعني إما نزع قلبه، أو تغيير ثلاثة قرارات كي تناسب تصميم مشروع غيرنا.
3. **لا يحتوي أياً من وحداتنا.** لا فيزا، ولا تذاكر طيران، ولا نقل بري، ولا دوام. الوحدات الأربع تُكتب من الصفر في كل الأحوال.

**ما نستفيده فعلاً من المفتوح المصدر**: المصادقة، والأدوار والصلاحيات، وآلية سجل النشاط، ولوحة إدارة، والتصدير وPDF. **تقدير التوفير: بين 15% و25% من جهد النسخة الأولى**، وهو تقدير تخطيطي لا رقم مؤكد. الجزء الأكبر — وحدات العمل وقواعدها وتقاريرها ولوحة الـOwner — يبقى مكتوباً خصيصاً لكم في كل السيناريوهات، بما فيها سيناريو تبني CRM جاهز.

**ما لم أفعله**: لم أثبّت شيئاً، ولم أشغّل Composer، ولم أنسخ كوداً، ولم ألمس `D:\visa` ولا `D:\RES` ولا `D:\دوام`، ولم أنفّذ Commit ولا Push، ولم أعتمد أي قرار. كل ما في هذا التسليم `مقترح`.

**ما أحتاجه منكم**: قراران، وسؤال واحد يسبقهما — مفصّلة في القسم 9.

---

## 1. Executive conclusion

**Build Caesar CRM as a purpose-built Laravel 13 modular monolith, reusing selected MIT-licensed packages for commodity capabilities. Do not adopt any complete open-source CRM as the application foundation.**

The decisive finding is not that the complete CRMs are bad software. It is that **what they would save is identical to what the packages save**, while what they additionally bring is a domain core that three approved decisions explicitly forbid, plus a maintenance and security surface we do not need. In Krayin's case there is also a hard environmental blocker that no amount of customization removes.

This is a recommendation, not a decision. Nothing in this round has been marked `معتمد`.

## 2. Files reviewed and sources checked

### Repository files read (read-only, per prompt order)

`CLAUDE.md`, `AGENTS.md`, `README.md`, `CONTEXT.md`, `docs/00-context/CURRENT_HANDOFF.md`, `docs/00-context/DECISIONS.md`, `docs/00-context/PROJECT_STATE.md`, `docs/00-context/TASK_BOARD.md`, `docs/01-planning/OPEN_SOURCE_REUSE_REVIEW.md`, `docs/01-planning/REQUIREMENTS.md`, `docs/01-planning/ROLES_PERMISSIONS.md`, `docs/01-planning/PRE_IMPLEMENTATION_GATE.md`, `docs/01-planning/HOSTING_DISCOVERY.md`, `docs/02-architecture/ARCHITECTURE.md`, `docs/02-architecture/DATABASE_STRATEGY.md`.

### External sources

26 official sources — project repositories, official documentation, release pages and Packagist entries — all checked on **2026-09-11**. The full URL list is section 9 of `../01-planning/OPEN_SOURCE_CANDIDATE_MATRIX_T002.md`.

### Files written in this round

| File | Action |
|---|---|
| `../01-planning/OPEN_SOURCE_CANDIDATE_MATRIX_T002.md` | Created — evidence tables, coverage matrix, strategy comparison, effort estimate, sources |
| `../01-planning/OPEN_SOURCE_REUSE_REVIEW.md` | Expanded — added the "نتائج جولة الفحص T-002" section; existing content preserved unchanged |
| `CLAUDE_T002_HANDOFF.md` | Created — this file |
| `TASK_BOARD.md` | T-002 status/result text only |

No other file was touched. Proposed changes to files outside scope are listed in section 10.

## 3. Verified facts versus inference

### 3.1 Verified — quoted from first-party sources on 2026-09-11

| # | Fact | Source |
|---|---|---|
| V-1 | `krayin/laravel-crm` latest stable is `v2.2.6`, released 2026-09-10, MIT, requires PHP `^8.3` and Laravel `^12.0` | GitHub + Packagist |
| V-2 | Krayin's stated server requirements: RAM **3 GB or higher**; MySQL **8.0.32+**; MariaDB **11.4 LTS+** (11.8 recommended); Composer 2.5+; Apache 2 or NGINX | Krayin repository README |
| V-3 | Krayin's dependency set includes `webklex/laravel-imap`, `google/apiclient`, `smalot/pdfparser`, `enshrined/svg-sanitize`, `mpdf/mpdf`, `barryvdh/laravel-dompdf`, `maatwebsite/excel`, `phpoffice/phpspreadsheet`, `prettus/l5-repository`, `konekt/concord`, `laravel/ui`, `laravel/sanctum` | Packagist |
| V-4 | Krayin releases `2.2.4` and `2.2.5` explicitly mention security fixes; the project is actively maintained | GitHub releases |
| V-5 | Krayin ships Arabic among its default locales and states RTL support | krayincrm.com localization documentation |
| V-6 | Laravel latest stable is `v13.31.0` (2026-09-08). Laravel 13 released 2026-03-17, PHP 8.3–8.5, bug fixes until Q3 2027, security until 2028-03-17 | laravel.com release notes |
| V-7 | Laravel 12: PHP 8.2–8.5, **bug fixes ended 2026-08-13**, security until 2027-02-24. Laravel 11 security ended 2026-03-12 | laravel.com release notes |
| V-8 | Laravel provides first-party support for **MariaDB 10.3+**, so the server's `10.11.18` is within support | laravel.com database docs |
| V-9 | `aureuserp/aureuserp` `v1.6.0` (2026-08-27), MIT, PHP 8.3+, Laravel 13, Filament 5, MariaDB 10.6+ / MySQL 8.0+ / PostgreSQL 16+ | GitHub + Packagist |
| V-10 | `espocrm/espocrm` is **AGPLv3**, PHP 8.3–8.5, MySQL 8.0+ / MariaDB 10.3+ / PostgreSQL 15+, and runs on its own framework, not Laravel | EspoCRM repository |
| V-11 | `relaticle/relaticle` is **AGPL-3.0**, built on Laravel and Filament | Relaticle repository |
| V-12 | Package versions, dates, licenses and PHP/Laravel constraints for Fortify, Sanctum, `spatie/laravel-permission`, `spatie/laravel-activitylog`, `spatie/laravel-medialibrary`, Filament, `spatie/laravel-backup`, `barryvdh/laravel-dompdf`, `maatwebsite/excel`, `openspout/openspout` | Packagist — full table in matrix §3.1 |
| V-13 | `spatie/laravel-activitylog` `5.1.1` requires **PHP `^8.4`** (quoted from its `composer.json`) | GitHub `composer.json` |
| V-14 | `openspout/openspout` `v5.11.3` requires **PHP `~8.4 \|\| ~8.5`**, extensions dom/filter/libxml/xmlreader/zip, and claims memory usage under 3 MB on large files | Packagist |
| V-15 | `maatwebsite/excel` `4.0.2` depends on `phpoffice/phpspreadsheet ^5.8` | Packagist |
| V-16 | Filament 5 documented requirements: PHP 8.2+, Laravel v11.28+, **Tailwind CSS v4.1+** | filamentphp.com installation docs |
| V-17 | `spatie/laravel-medialibrary` requires `ext-exif`, `ext-fileinfo`, `ext-json`; its image optimizers are optional and depend on system binaries (jpegoptim, optipng, pngquant, svgo, gifsicle, avifenc) | Packagist + Spatie docs |
| V-18 | Official Laravel starter kits are React, Vue, Livewire and Svelte; the Livewire kit uses **Flux UI**, which has a free tier and a **paid Pro tier** | laravel.com/starter-kits + fluxui.dev |

### 3.2 Inference — my analysis, not quoted fact

| # | Inference | Based on |
|---|---|---|
| I-1 | Krayin cannot run on the current host without a database-engine change by the provider or a hosting move | V-2 vs `MariaDB 10.11.18` (D-026) |
| I-2 | Adopting Krayin would require either gutting its core or amending D-021, D-033 and D-034 | V-3 + Krayin's documented domain model vs approved decisions |
| I-3 | Starting a new project on a Laravel 12 base means starting on a branch already in security-only mode | V-7 |
| I-4 | The commodity work a complete CRM saves is the same work the packages save, so a fork adds no net saving here | Coverage matrix §4 |
| I-5 | The effort saving from reuse is roughly 15–25% of v1, concentrated in infrastructure | Category weighting in matrix §6 — **a planning estimate, not a measurement** |
| I-6 | `spatie/laravel-medialibrary` is a poor fit for v1 because our attachment rules are narrow business rules we must own and test regardless | V-17 + D-022/D-023 + shared-hosting constraints |
| I-7 | Filament is a reasonable admin-panel candidate but a poor employee-screen candidate, because per-resource query scoping is manual and one mistake breaks D-019 | Filament's resource model + `LEGACY_EVIDENCE_T001.md` §5 |
| I-8 | `phpspreadsheet`-based export is risky under `memory_limit=128M` and `max_execution_time=30` | V-15 + host limits |

### 3.3 Unverified — must not be built upon

| # | Item | Why it matters |
|---|---|---|
| U-1 | Whether PHP 8.4 runs for the CRM domain **and from the terminal**, with required extensions | Determines the PHP floor, and therefore which package versions are available |
| U-2 | Availability of `mysqldump`, shortest allowed Cron interval, JetBackup schedule and retention | Determines whether `spatie/laravel-backup` has any real value |
| U-3 | Arabic shaping and RTL quality in `dompdf` versus `mpdf` | Determines the PDF engine; **not tested in this round** |
| U-4 | Filament's per-request memory footprint under `128M` and 20 entry processes | Determines whether an admin panel is operable on this host |
| U-5 | `vendor/` file count against the 88,039 remaining inode budget | Hard account limit |
| U-6 | Which `spatie/laravel-activitylog` line still supports PHP 8.3 | The fallback plan if U-1 fails |
| U-7 | Current release numbers for EspoCRM and Relaticle | Not captured; does not change their rejection, which rests on license and framework |
| U-8 | Maintenance state of `venturedrake/laravel-crm` | Excluded without deep review; not padded into the list |

## 4. Ranked candidates

### Complete CRM foundations

| Rank | Candidate | Verdict |
|---|---|---|
| 1 | **None** | No complete CRM is recommended as the foundation |
| 2 | `aureuserp/aureuserp` | Closest technically compatible option (MIT, Laravel 13, MariaDB 10.6+). **Rejected** on scope, maturity and domain conflict. Useful as a read-only reference for module/plugin structure |
| 3 | `krayin/laravel-crm` | **Rejected** — hard DB blocker, memory guidance, and three business-rule conflicts. Useful as a read-only reference for lists, fields and Arabic/RTL handling |
| 4 | `relaticle/relaticle` | **Rejected** — AGPL-3.0 and a generic sales-CRM core |
| 5 | `espocrm/espocrm` | **Rejected** — not Laravel (violates D-006) and AGPLv3 |

### Package shortlist

| Tier | Packages |
|---|---|
| **Recommended** | `laravel/framework 13.x`, `laravel/fortify`, `spatie/laravel-permission` |
| **Conditional** | `spatie/laravel-activitylog` (wrapped in an owned audit service; raises PHP floor to 8.4), Filament (admin panel only, after a measured PoC), `spatie/laravel-backup` (one layer only, after hosting checks), `openspout` or CSV for export, `mpdf` or `dompdf` after an Arabic PoC |
| **Deferred** | `laravel/sanctum` — only if the mobile attendance channel is approved |
| **Not recommended for v1** | `spatie/laravel-medialibrary`, official starter kits as-is, `maatwebsite/excel` |
| **Rejected** | `spatie/laravel-pdf` and Browsershot (require Node + Chromium on the server) |

## 5. Work that can genuinely be reused

| Capability | Reused from | What it actually gives us |
|---|---|---|
| Authentication, sessions, password reset, 2FA | `laravel/fortify` | Backend logic without dictating a frontend — compatible with the still-open frontend decision |
| Role and permission storage, `Gate` integration, permission caching | `spatie/laravel-permission` | The storage and lookup layer for the permission matrix |
| Activity/audit recording mechanism, before/after values | `spatie/laravel-activitylog` | The table, the observers and the diff plumbing |
| Admin CRUD, tables, filters, dashboards | Filament (conditional) | Back-office screens: departments, users, reference lists, stuck-outbox monitor |
| Queue, scheduler, outbox processing via Cron | Laravel core | The job plumbing behind D-027 |
| Spreadsheet and PDF writing | `openspout` / `mpdf` (after PoC) | The file-format layer only |
| Filesystem abstraction for portable attachment storage | Laravel Filesystem | Keeps D-031 storage portability intact |
| Migration tooling for `expand/contract` deploys | Laravel core | The mechanism behind the zero-data-loss migration target in D-031 |

## 6. Work that remains custom regardless of choice

Nothing on this list is available from any candidate examined:

1. **Visa requests** — fields, states, transitions, edit requests, numbered corrections, approval mechanism.
2. **Booking tickets** — passengers, supplier, per-state calculation rules, the refund/sale mutual-exclusion constraint, correction with mandatory attachment.
3. **Ground transport** — its cycle and its relationship to the ticket, and its separate finance recipient.
4. **Shared attendance/HR module** — the 06:00 work-day boundary, the 36-hour open-session cap, the overtime precondition, periodic checkpoints, leave approvals, HR reporting.
5. **Row-level isolation and rejection tests** — every `لا` cell in the permission matrix needs a test proving the action fails *without revealing whether the record exists*.
6. **Finance notification pipeline** — event identity key, batch key, retry, duplicate suppression, and a visible failure queue with safe reasons.
7. **Per-currency reporting** — totals separated by currency with no base currency and no conversion (D-034).
8. **Department-head dashboards and the Owner executive summary.**
9. **Attachment policy enforcement** — 10 files, 10 MB, four MIME types, private storage outside the web root, checksum verification.
10. **Dated organizational attribution** — so a report about a past period does not change when an employee moves department or changes role.
11. **Backup, restore and hosting-migration runbooks** — operational procedures, not packages.

## 7. Risks

### Hosting

| # | Risk | Impact |
|---|---|---|
| H-1 | PHP terminal default is `8.2.33` while Laravel 13 needs 8.3+ and two shortlisted packages need 8.4 | Blocks the package list until verified (U-1) |
| H-2 | `memory_limit=128M`, `max_execution_time=30` | Any panel, export or PDF must be measured, and heavy work moved to background jobs |
| H-3 | `upload_max_filesize=2M`, `post_max_size=8M` versus the required 10 files × 10 MB | The CRM domain's PHP settings must be raised before attachment testing |
| H-4 | 88,039 remaining inodes against a full `vendor/` tree | Needs measurement before committing to a package set (U-5) |
| H-5 | 2 GB account memory, 20 entry processes | Rules out any candidate recommending 3 GB; constrains Livewire-heavy panels |
| H-6 | Filament requires Tailwind 4.1+, i.e. a Node build step | Must be planned inside the D-030 pipeline, not on the production host |

### License

| # | Risk |
|---|---|
| L-1 | AGPLv3 candidates (EspoCRM, Relaticle) impose source-disclosure obligations on network users — tolerable internally, restrictive if the system is ever sold |
| L-2 | The Livewire starter kit's Flux UI has a paid Pro tier; adopting the kit casually could pull in a commercial dependency |
| L-3 | MIT candidates and all shortlisted packages require preserving copyright/licence notices for any copied text or code |
| L-4 | Transitive dependency licences have **not** been audited; that audit belongs to the first `composer install`, outside this round |

### Security

| # | Risk |
|---|---|
| S-1 | A permission package creates a false sense of safety. `spatie/laravel-permission` answers "does this user hold the permission", never "on which row" — D-019 and D-033 are Policy/Scope/test work |
| S-2 | `activitylog` is not tamper-evident. Without an owned wrapper it can be deleted by the runtime DB user and can silently record passport numbers, contradicting the encryption plan in `../02-architecture/DATABASE_STRATEGY.md` |
| S-3 | Adopting a complete CRM inherits an attack surface we neither need nor exercise (IMAP client, Google API client, PDF parsers, SVG sanitizer) |
| S-4 | Filament resources default to unscoped queries; each one needs explicit scoping, and each needs a rejection test |

### Upgrade

| # | Risk |
|---|---|
| P-1 | A Laravel 12 base (Krayin) begins in security-only mode as of 2026-08-13 |
| P-2 | Vendor divergence: changing business rules inside a third-party CRM turns into a real fork, and upgrades stop |
| P-3 | AureusERP's `1.x` line is young and single-team; breaking changes between minor releases are plausible |
| P-4 | Package-level upgrade risk is distributed and survivable — one package stalling does not freeze the system |

## 8. Conflicts recorded against approved decisions

Per `CLAUDE.md`, these are recorded, not resolved. **No approved decision was changed.**

| Decision | Candidate that conflicts | Recorded as |
|---|---|---|
| `D-006` (Laravel mandatory) | EspoCRM | Candidate rejected |
| `D-021` (no central customer record) | Krayin, AureusERP, Relaticle | Candidates rejected |
| `D-026` (MariaDB 10.11.18) | Krayin (requires 11.4 LTS+) | Candidate rejected |
| `D-033` (no record transfer) | Krayin | Candidate rejected |
| `D-034` (no base currency / FX) | Krayin, AureusERP | Candidates rejected |

No decision needs amending for the recommended path — that is itself an argument for it.

## 9. Open questions requiring an answer

| # | Question | Who answers | What it unblocks |
|---|---|---|---|
| Q-1 | Does PHP 8.4 run for the CRM domain **and from the terminal**, with `pdo_mysql`, `mbstring`, `intl`, `bcmath`, `fileinfo`, `openssl`, `curl`, `zip`, `gd`/`imagick`, `exif`? | Hosting check (Codex/Owner) | The entire package list, and Laravel version lock |
| Q-2 | **Is selling or redistributing Caesar CRM to another company a real future possibility?** | Owner | If "no", AGPL candidates could be reconsidered later; if "yes", they stay permanently excluded |
| Q-3 | Frontend direction — server-rendered Blade, Livewire, or Inertia? Still undecided in `../02-architecture/ARCHITECTURE.md` | Owner + Codex | Whether Filament fits, whether Node enters the pipeline, and which starter kit (if any) applies |
| Q-4 | Is a mobile attendance channel in v1? (already open in the gate) | Owner | Whether `laravel/sanctum` is needed at all |
| Q-5 | Is a PHP floor of **8.4** acceptable, or must we stay on 8.3? | Owner + Codex, after Q-1 | Whether `activitylog 5.x` and `openspout` are available |
| Q-6 | `mysqldump`, shortest Cron interval, JetBackup policy | Hosting check | Whether `spatie/laravel-backup` earns a place |
| Q-7 | Should a limited PoC be authorized **outside production and outside this repository** to measure Filament memory, Arabic PDF output and `vendor` inode count? | Owner | Closes U-3, U-4, U-5 — the three items blocking final package selection |

Q-1 and Q-7 are the two that unblock the most. Q-2 is the only one that could change a rejection.

## 10. Proposed changes to files outside this task's scope — not applied

Listed here per the prompt; **none of these edits were made**.

| File | Proposed change |
|---|---|
| `PRE_IMPLEMENTATION_GATE.md` | Group 0's open-source item is ready to be checked once the Owner decides. Suggested closing text: "المسار المعتمد: Laravel مخصص مع حزم منتقاة؛ لا يُتبنى CRM كامل. Krayin وAureusERP مرجعان قرائيان." |
| `PRE_IMPLEMENTATION_GATE.md` §9 | Add an explicit sub-item: "قياس عدد ملفات `vendor` مقابل حد 200,000 قبل تثبيت مجموعة الحزم" — an account limit the gate does not currently name |
| `../02-architecture/ARCHITECTURE.md` | Once decided, record the application base (Laravel 13) and the package set under "التقنية المعتمدة"; the frontend row stays open pending Q-3 |
| `../02-architecture/adr/` | Create `0007-application-foundation-and-reuse.md` — draft wording in section 11 |
| `DECISIONS.md` | Add `D-045` once approved — draft wording in section 11; `D-035` through `D-044` were assigned later to authentication, UX resilience, sessions, mobile attendance, unified notification, Owner-summary, configurable-policy, and day-boundary decisions |
| `../01-planning/BACKLOG.md` | Record the deferred PoC (Filament memory, Arabic PDF, inode count) as a tracked item so it is not lost |
| `PROJECT_STATE.md` | Update "العمل الحالي" and "الخطوة التالية" after Codex review |

## 11. Proposed ADR and decision wording — **not approved**

> **This is draft wording for review. It is `مقترح`. Do not treat it as approved and do not record it in `DECISIONS.md` until the Owner says so.**

### Draft `D-045`

> يُبنى تطبيق Caesar CRM على Laravel 13 كـModular Monolith مخصص، مع إعادة استخدام حزم مفتوحة المصدر منتقاة بترخيص MIT للقدرات العامة: المصادقة، والأدوار والصلاحيات، وآلية سجل النشاط، ولوحة الإدارة، والتصدير وتوليد PDF. لا يُتبنى أي مشروع CRM كامل أساساً للتطبيق. يبقى `krayin/laravel-crm` و`aureuserp/aureuserp` مرجعين قرائيين بلا نسخ كود. لا تُثبَّت أي حزمة قبل إغلاق فحوص الاستضافة المتبقية وفتح مرحلة التنفيذ.

### Draft ADR `0007-application-foundation-and-reuse.md`

> **العنوان**: أساس التطبيق وسياسة إعادة استخدام المفتوح المصدر
>
> **الحالة**: `مقترح`
>
> **السياق**: قبل كتابة أول سطر كود، طُلب تحديد ما إذا كان يمكن اختصار العمل بالبناء فوق CRM مفتوح المصدر كامل. فُحص `krayin/laravel-crm` كمرشح أول إلزامي، إضافة إلى `aureuserp/aureuserp` و`espocrm/espocrm` و`relaticle/relaticle`، وإحدى عشرة حزمة Laravel، بمصادر رسمية في 2026-09-11.
>
> **القرار**: Laravel 13 كأساس، مع حزم منتقاة للقدرات العامة، وبناء وحدات الفيزا والحجوزات والنقل البري والدوام خصيصاً.
>
> **الأسباب**:
> 1. `krayin/laravel-crm` يشترط رسمياً MariaDB 11.4 LTS فما فوق، والخادم المعتمد في D-026 هو MariaDB 10.11.18، ويوصي بذاكرة 3GB مقابل سقف حساب 2GB.
> 2. نواة كل CRM كامل مفحوص هي سجل عميل مركزي وقمع مبيعات وعملة أساس، وهي ثلاثة أشياء تمنعها D-021 وD-033 وD-034.
> 3. لا يغطي أي مرشح أياً من وحدات النسخة الأولى الأربع.
> 4. ما يوفّره الأساس الكامل هو نفسه ما توفره الحزم، فلا يوجد توفير صافٍ يبرر تبعية الـVendor وسطح الصيانة الإضافي.
> 5. Laravel 13 مدعوم بإصلاحات حتى الربع الثالث 2027 وأمان حتى 2028-03-17، ويدعم رسمياً MariaDB 10.3 فما فوق.
>
> **البدائل المرفوضة**: البناء فوق Krayin؛ البناء فوق AureusERP؛ EspoCRM (ليس Laravel، وAGPLv3)؛ Relaticle (AGPL-3.0 ونواة مبيعات عامة).
>
> **النتائج**: قواعد العمل والعزل والتدقيق تبقى في كود يملكه المشروع. لا يُعدَّل `vendor`. كل حزمة تدخل بمتطلب معلن وإصدار مثبت. تبقى قائمة الحزم مقترحة حتى تُغلق فحوص الاستضافة.
>
> **قرارات مرتبطة**: D-006، D-008، D-012، D-021، D-026، D-033، D-034، وADR-0003.

## 12. What Codex is asked to do

1. **Verify the decisive facts independently**, especially V-2 (Krayin's MariaDB 11.4 requirement), V-7 (Laravel 12 bug-fix EOL), V-8 (Laravel supports MariaDB 10.3+), and V-13 (activitylog requires PHP 8.4). If any of these is wrong, the recommendation must be re-examined — V-2 in particular carries a large share of the Krayin rejection.
2. **Challenge the two judgement calls** where reasonable people could disagree: rejecting `spatie/laravel-medialibrary` (I-6) and limiting Filament to the admin panel (I-7). Both are recommendations against popular packages and deserve a second opinion with evidence.
3. **Close the hosting checks** in Q-1 and Q-6 — they block more than this task.
4. **Do not implement anything.** No `composer` command, no installation, no scaffolding.
5. Bring the results to the Owner item by item, then record only what is approved.

## 13. What the Owner is asked to decide

1. **Approve or reject the recommended path** (custom Laravel 13 + selected packages).
2. **Answer Q-2**: is future commercial sale of the system a real possibility? This is the only answer that could reopen a rejected candidate.
3. **Authorize or decline a limited PoC** (Q-7), outside production and outside this repository, to measure the three unverified items blocking final package selection.

Until (1) is answered, the last item in Group 0 of `../01-planning/PRE_IMPLEMENTATION_GATE.md` stays open, and `P-03` (authentication) stays paused.

## 14. Compliance statement for this round

- No application code written; no scaffolding; no Composer or package installation; no repository cloned into the project.
- No database created; no migrations; no deployment; no commit; no push.
- No read, write, edit or delete inside `D:\visa`, `D:\RES` or `D:\دوام`.
- No approved decision changed; no item marked `معتمد`.
- Only the four files listed in section 2 were written.
- No secrets, credentials or production data appear in any output.
- `P-03` was not started; no unrelated planning topic was opened.
