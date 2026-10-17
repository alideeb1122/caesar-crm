# S-03 V2 — employee visa creation

## Accepted checkpoint, 2026-10-18

**V2-a schema ACCEPTED** on exact source `152acf5007d2d2cbace9fd3deab598ef0b173627`: [CI39070127199](https://github.com/alideeb1122/caesar-crm/actions/runs/39070127199) and [MariaDB39070127154](https://github.com/alideeb1122/caesar-crm/actions/runs/39070127154), job117505831770, SUCCESS. Completed-job counts independently read without printing environment/log contents:131new request schema tests/723assertions passed THREE times, initially/after isolated last4 rollback/recreate/after full recreate. Catalog78/1183 three times, identity556/8524 twice,email42/735 twice,staff34/554 twice,recovery198/3282 three times and all historical rollback gates retained. General PHP8.4, secret scan and production bundle build passed; build is not deployment. Earlier e62fb53 failed candidates below are superseded, not waived.

Claude implementation and two targeted read-only reviews completed; Codex complete source/test/workflow/claim review, currency-width regression and exact metadata-order correction. All workers/path locks released. New migrations/tests/workflow are committed/pushed on existing feature/s03-visa-catalog-management, no PR/merge/live migration/upload/account/mail/legacy change. Working runtime matches accepted source; only user tools/ops is untracked and untouched. Acceptance documentation after this source is local-only, not new runtime. No employee-visible create endpoint yet and no fake request stages. Next bounded work: actual idempotent creation/never-reused VIS allocation; real private attachment scanning prerequisite below remains before public operational creation. Full visa completion and Owner-recovery reminder are NOT triggered.

## V2-a: persistence foundation, 2026-10-17

Base `ae46856`; accepted catalog runtime `af26b97`. Owner requests continuation with Claude implementing the larger share and Codex independent review. This first bounded slice is schema only, not an employee-visible create workflow or deployment. Claude read-only plan `574d564c-b10c-4a00-bded-11d518851137` inspected by Codex; no Git-visible read-only violation. Sources: [visa workflow](../01-planning/VISA_WORKFLOW_SPEC.md), [approved model](../02-architecture/data-model/03-visa-requests.md), D-139–168 and D-195.

### Reviewed scope and implementation choices

- Four atomic MariaDB migrations000019–000022: `visa_requests`, `visa_travelers`, `visa_request_versions`, `visa_state_transitions`. Existing catalog/auth migrations unchanged. Each refuses populated down(), preserving historical data.
- Request: approved business fields, eight bilingual catalog-name snapshots, explicit route snapshot, independent payment/customer/status/currency, DECIMAL(18,3) sale/cost (no float/profit column), current_version and timestamps. Customer name200, phone40, transport endpoints120 and catalog/custom names120 are technical storage bounds, not newly mandatory business input. Currency storage VARCHAR(8) with byte-exact three-letter allowed-value CHECK: padded USD reaches the CHECK rather than VARCHAR(3) silently trimming it. Application input bounds/normalization remain required before exposure, as for all text. Public identifier VARCHAR(24) accepts VIS plus6–20 ASCII digits for future unsigned64-bit allocator; allocation/no-reuse is NOT implemented here.
- `other` permits optional country, no visa type/service. Supplier may be absent (workflow says optional conditional), but cannot combine managed/custom values. A chosen catalog reference requires its Arabic name snapshot; English optional. No FK/snapshot on absent catalog reference, and non-null display snapshots cannot be blank. No invented English-name uniqueness or catalog composite-unique alteration. Active/country membership and matching historical names are create-service invariants, not claimed by this schema.
- Traveler: passport display and uppercase ASCII alphanumeric normalized key max80, unique within request; unique display position1–20 also bounds maximum count, while minimum1 and transactional whole-list validity remain service duties. No extra traveler personal fields/timestamps beyond approved dictionary.
- Versions: JSON object approved snapshot, JSON arrays of1–20 passports and attachment IDs, unique positive request/version, source_kind nonblank, nullable source_id, approver FK/time and nullable lock time. No invented closed source_kind enum that would block future approved review paths. Initial creator as snapshot author is NOT a managerial approval; exact create semantics will be documented/tested before exposure. Empty attachment arrays permitted in persistence preparation only, never proof of readiness.
- State history: six byte-exact states, NULL from only for initial submitted, subsequent different from/to; nonblank event_type, source kind/id both present or both absent, actor FK and nonblank role snapshot, nullable nonblank reason, UTC timestamp. Do not restrict every event to created or fabricate later review-source IDs.
- Deliberately deferred: command_attempts FK/command_id and create attempt, dedicated never-reused VIS allocation, preparation_status and real private scanned attachments, review tables/guards, void/archive columns and finance. They MUST land before their consumers; no create endpoint is enabled on these four tables alone. No fake scanner, no mock records, no missing-column consumer.

### Acceptance

Focused real MariaDB `VisaRequestSchemaTest`: valid/invalid mode, FK/snapshot, supplier, route, exact enums including padded/case rejection, explicit flag/no default, precise nonnegative money, public ID uniqueness, within-request passport/position uniqueness and cross-request allowance, JSON type/length, version uniqueness, legitimate initial/subsequent transitions and invalid equality, FK restriction, populated rollback refusal. Use isolated test DB guard; no SQLite/mocked DB acceptance.

Strict workflow: run new schema gate initially, after isolated last4 rollback/recreate (18 then22 migrations) and after full recreation; catalog rollback shifts4->8, all later initial rollback offsets+4, sequential1 unchanged. Preserve every previous test/filter/strict flag. Catalog recreate restores22 records. Reset must explicitly prove all four new tables absent. Independent full local PHPUnit with intl+zip, Pint, PHP lint, Node regressions and diff plus exact-source CI/MariaDB required. No live operation.

## Next dependency boundary

After acceptance, register idempotent creation backend plus dedicated VIS allocator/shared command schema, followed by real private attachment preparation/scanning and purchased Vuexy AR/EN create/list/detail/history. Do not mark visa complete or notify Owner recovery reminder at schema acceptance.

## Claude V2-a implementation handoff, 2026-10-18

Status: implemented locally, awaiting Codex independent review and exact-source strict MariaDB CI. Not committed. No further slice started.

Touched only: migrations `2026_10_17_000019`–`000022`, `tests/Feature/VisaRequestSchemaTest.php`, `.github/workflows/mariadb-contract.yml`, and this section. Existing migrations unchanged.

- Every CHECK guards nullable operands with explicit `IS NULL`/`IS NOT NULL` branches so none can evaluate UNKNOWN (MariaDB accepts NULL CHECK results). Enum CHECKs use `BINARY` on `ascii_bin` columns, rejecting padded/case variants; currency is `VARCHAR(8)` after Codex correction below.
- `public_id` VARCHAR(24) ascii, `^VIS-[0-9]{6,20}$` with newline rejection; uniqueness only, no allocator.
- Passport canonical key is `ascii_bin` VARCHAR(80), `^[A-Z0-9]{1,80}$`; traveler has no timestamps.
- Versions: `source_kind` open lowercase identifier (no closed enum); attachment array accepts empty; passports array 1–20.
- Transitions: `NULL -> submitted` only for initial; otherwise both statuses valid and different. `event_type`/`source_kind` open lowercase identifiers; source kind/id paired. `actor_role_snapshot` restricted to existing `roles.key` values. No command column.
- Deviation to review: open identifiers use the audit-style `^[a-z][a-z0-9_]*` format, stricter than "nonblank"; role snapshot uses the existing four role keys rather than nonblank only.

Local gates: full PHPUnit (intl+zip) 1526 tests, 525 passed, 1001 skipped, 3699 assertions, no failure; `VisaRequestSchemaTest` 130 cases all skipped locally (no isolated MariaDB) — not verified on real DB. Pint test passed, `php -l` clean on 5 files, `git diff --check` clean.

CI: new initial gate; isolated `--step=4` asserts four tables absent, catalog intact, 18 then 22 migrations; catalog rollback `--step=8` asserts all eight visa tables absent and restore to 22; downstream offsets 5/6/8/10/12/13/14/15/16 → 9/10/12/14/16/17/18/19/20, sequential `--step=1` unchanged; reset asserts the four tables absent; full recreate reruns the gate. All prior filters/flags retained.

Service-only invariants (not schema): 1–20 travelers minimum/whole-list atomicity; catalog type/service country membership and active state; snapshots equal live catalog names and service route flag; department equals creator's current department and creator role; `current_version` equals latest version and travelers equal its passports; status written only with one transition, exactly one initial transition per request; passport display/canonical normalization; never-reused VIS allocation; command idempotency; attachment readiness.

## Codex independent review, 2026-10-18

Read all four migrations, complete new schema test and workflow diff against the approved model; existing migrations/tests unchanged. Explicitly verified rollback offsets4/8/9/10/1/12/14/16/17/18/19/20 and all previous strict filters. Applied clean-code/test/docs guards. Fixed currency width to8 with exact allowlist and added USD-space rejection case: width3 could silently trim input before CHECK. Technical identifier shape and fixed role keys match existing audit/roles contracts and do not introduce configurable roles. Claude targeted read-only review completed4turns, readOnlyViolation=false; no runtime must-fix, stale currency handoff M1 corrected. Other full-bound text normalization, JSON element semantics and exact initial-history cardinality remain explicit create-service obligations, not database guarantees.

Independent final local PHP8.5 with intl+zip:1527 tests,525 passed,1002 environment skips,3699 assertions, no failure; all131 new DBcases require actual isolated MariaDB before acceptance. Pint,5PHP lints,Node21 and diff checks pass. No changed UI/assets or browser acceptance claimed; purchased Vuexy integration remains intact. Exact-source strict CI is pending; no commit/deployment/live schema proof at this checkpoint. All Claude paths released/no active worker.

### First immutable CI correction

Source e62fb53, CI39069680620/MariaDB39069680612/job117504508716 not accepted: PHP8.4 gate passed,131new schema cases actually exercised with one exact-metadata ordering failure (722assertions); default metadata collation orders underscores differently than byte-sorted expectation. Codex adds explicit BINARY ordering to FK and CHECK metadata queries without relaxing any assertion or runtime constraint. Secret scan also flagged historical ae46856 verification prose consisting of catalog test counts; original source/finding inspected, current wording clarified and ONLY that exact commit/path/rule/line fingerprint added, not a path/rule exclusion. No runtime credential was involved. All corrected-source gates must rerun; live unchanged.

### Required before operational employee creation

Fresh read-only source check confirms [pre-implementation gate](../01-planning/PRE_IMPLEMENTATION_GATE.md) lines19,200–201 and [hosting discovery](../01-planning/HOSTING_DISCOVERY.md) lines72–83 still require a selected/proven private malware scanner. Shared hosting exposes neither Imunify360 nor ClamAV to the app; public VirusTotal is not approved for passports. A private API or isolated VPS scanner needs separate approved integration before attachments can be enabled and the employee flow called ready. This does not block isolated schema/idempotency work, and does not authorize VPS/hosting changes here.

Targeted delta review by same Claude: ACCEPT/no blockers,6turns/readOnlyViolation=false. Codex verified original flagged historical source and exact fingerprint via safe filtered CI output; reviewer had no Git/log tools and explicitly relied on this evidence. Both metadata comparisons remain exact; two ORDER BY changes provide deterministic byte order. No test/scan waiver or runtime change in this correction. Pint/lint/diff independently pass; corrected-source CI pending.
