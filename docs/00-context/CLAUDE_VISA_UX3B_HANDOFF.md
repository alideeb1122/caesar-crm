# V-UX3b implementation handoff (Claude) — workspaces, request search and filters

The source is uncommitted on `feature/s03-visa-catalog-management` (base `f9ad607`). Nothing is deployed. This is **not** source acceptance, hosted acceptance, finance inbox acceptance, Sheet work, or closure of the visa workflow. Codex owns the canonical docs, the independent review and the exact-source MariaDB CI run.

## Root causes and fixes

| # | Root cause | Fix |
|---|---|---|
| 1 | `StaffController::page` passed only user/department/role/sessions, so `staff/home` showed a static banner, and the VISA head was told visa tools were not connected (`staff.ready_help`). | The home page calls the new `VisaRequestSearch::employeeSummary` / `headSummary` only for an active VISA employee or head. Counts come from the active guard and the recorded request notice. Employee: a returned list (reason, return time, correction link) and a separate awaiting-head list. Head: a resubmitted list (claim/decide link, or Open when files are not ready or another head holds the claim), new requests split by file readiness, and request notices grouped delivered / pending / attention / **superseded**. If a read fails, the page shows `unavailable`, never zero. Non-VISA and inactive departments keep the old home. Responses are `no-store, private`. |
| 2 | `EmployeeVisaRequests::own` and `HeadVisaReviews::queue` only took a page size. | The new read service `app/Visa/VisaRequestSearch.php` builds three scopes, each with a fresh guard: `EmployeeVisaAccess` (own requests, current department), `HeadVisaAccess` (current department) and `OwnerSessions::transactionAsCurrent` (all departments, read-only). Search is literal and escaped: public_id, customer, AR/EN country/type/service snapshots, and passports through `EXISTS` (one row per request). Filters: status, review stage, inclusive submission dates, employee (head/Owner), country and supplier. Choices are drawn from the reader's own scope, at most 200. `own()` and `queue()` keep their contracts unchanged. The head's default `view=queue` reproduces the queue rule exactly; `view=all` lists pending-file requests with an honest "files not ready" badge. Detail commands still check readiness themselves. |
| 3 | The header search only filtered sidebar text. | `layouts/workspace` gets a separate server-rendered GET `form.workspace-request-search` (`lang`, `q`) when `$workspaceRequestSearch` is set: employee → own list, VISA head → reviews list (the sole submit button carries `name="view" value="all"`), Owner → `/owner/workspace/visa` on every Owner page. Other roles keep menu-only search. The menu JS is untouched. Below 768px the menu filter hides while the request search is present; the drawer menu stays available. |
| 4 | The list views showed approved and new submitted rows the same way. | The new `_list` / `_stage` partials show the stored business status next to the current stage (existing `visa_review_ui.stages` labels, plus "waiting for initial approval" / "initially approved"). They also show the return reason and time and role-specific links only. Nothing mutates from a list or dashboard. |
| 5 | Owner `workspace/visa` was a placeholder. | `OwnerController::workspace` renders `owner.visa` for `visa`, using the same filters. There are no action links, no detail route, no recipients, storage keys, hashes or payloads. |
| 6 | The head `_select.blade.php` listed route fields on every request. | `transport_from` / `transport_to` sit in a native `<details>` group with help text. It is open when the request has a route snapshot, a route field is in the retained selection, or a route field has an error. The checkboxes always stay real and submittable (works without JS). Command permissions and payloads are unchanged. |

Review repairs requested by Codex (this session):

1. **Superseded notices.** `superseded_by_correction` is now its own `superseded` bucket, labelled "replaced by a correction notice (not confirmed sent)" in AR/EN. It is never counted as delivered.
2. **Passport search.** The normalized passport match runs only when the input matches `^[A-Za-z0-9 ]+$`. In that case spaces are removed and the term is uppercased. Anything else, for example `N%`, `N_` or `N-123`, uses the escaped literal LIKE only.
3. **Filter validation.**
   - IDs: at most 18 digits (always fits a signed 64-bit integer).
   - `per_page`: must be exactly `10|25|50|100`; anything else, e.g. `25garbage`, is reported as invalid and falls back to 25.
   - `page`: validated as `[1-9][0-9]{0,8}` and passed explicitly to `paginate`. A malformed page is reported and treated as page 1.
   - Statuses: reuse `VisaChangeRequests::STATUSES`.
   - Invalid fields are dropped, listed in a warning alert, and marked `is-invalid`.
   - Dates are inclusive `submission_date` bounds; a reversed range drops only `to` and reports it.
4. **Selected choices outside the 200-option bound.** A selected choice beyond the bound is added back from the same scope. One outside the scope is added unnamed as "selected choice (not among your requests)" and stays selected, so the form never shows All while the list is filtered by it. No unscoped names are ever shown.

## Paths (all released below)

- New source:
  - `app/Visa/VisaRequestSearch.php`
  - `lang/{ar,en}/visa_workspace.php`
  - `resources/views/owner/visa.blade.php`
  - `resources/views/visa/requests/{_filters,_list,_stage}.blade.php`
- Changed source:
  - `app/Http/Controllers/{OwnerController,StaffController,VisaRequestController,VisaReviewController}.php`
  - `lang/{ar,en}/visa_review_ui.php` (route group strings)
  - `resources/views/layouts/workspace.blade.php`
  - `resources/views/owner/layout.blade.php`
  - `resources/views/staff/{home,layout}.blade.php`
  - `resources/views/visa/requests/index.blade.php`
  - `resources/views/visa/reviews/{index,_select}.blade.php`
- CSS (deviation from a new stylesheet, additive only): `public/css/visa-request.css` (+55 lines, scoped `.visa-request-search*`, `.visa-workspace-*`, `.visa-route-fields`, `.visa-request-reason`) and `public/css/vuexy-workspace.css` (+3 lines, `.workspace-request-search`, `.has-request-search`). No global selector changed.
- Tests: new `tests/Feature/VisaWorkspaceHttpTest.php` (6 MariaDB HTTP cases) and `tests/Unit/VisaWorkspaceViewsTest.php` (5 synthetic cases).
- CI: `.github/workflows/mariadb-contract.yml` adds `|VisaWorkspaceHttpTest` to both the initial and the full-recreation `VisaReviewHttpTest|VisaEntryResubmitHttpTest` filters. No gate was removed and no migration count changed.

## Old-test changes (each minimal)

- `tests/Feature/OwnerWorkspaceTest.php`: the old "exactly one form" assertion is replaced by an exact inventory on **every** authenticated Owner workspace page:
  - Total forms: 2, or 3 on `visa`.
  - The `#workspace-logout` POST: correct action, only `_token`.
  - Exactly one POST form on the page.
  - Exactly one header GET `workspace-request-search`: action `owner.page(visa)`, inputs exactly `[lang, q]`, `lang` equal to the locale, an unnamed button.
  - On `visa`, exactly one `main` GET filter form with that action and no `_token`.

  All the other old assertions are unchanged.
- `tests/Unit/VisaReviewViewsTest.php` (queue fixture): the row gains the new list fields (`stage`, `files_ready`, `status`, `submission_date`, `return_reason`, `returned_at`, `resubmitted_at`). The view data gains `filters` (from the real `filters([], 'head')`), `invalid` and `options`. The stage label, link, pagination and escaping assertions are unchanged; the head list deliberately reuses `visa_review_ui.stages`.
- `tests/Feature/VisaRequestPresentationTest.php` (own-list fixture): adds `filters` / `invalid` / `options`. Assertions are unchanged.
- No existing HTTP test reads "the first form" generically. The only form regex (`VisaRequestPresentationTest:160`) targets the create action, which differs from the toolbar action.

## Verification run here (Windows, PHP 8.4, no local MariaDB)

- Targeted PHPUnit (`VisaWorkspace*`, view/presentation tests, `OwnerWorkspaceTest`, `VisaReviewHttpTest`, `VisaRequestHttpTest`, `EmployeeVisaRequestsTest`, `VisaEntryResubmitHttpTest`, `VisaChangeReviewHttpTest`, `StaffHttpTest`, `FinanceDeliveryHttpTest`, `VisaInitialApprovalTest`): **313 tests, 225 passed, 88 skipped, 0 failed, 2287 assertions.** All 88 skips are MariaDB-gated. That includes all 6 new `VisaWorkspaceHttpTest` cases and the revised `OwnerWorkspaceTest`, which therefore have **not run yet**. These skips are not acceptance.
- JS: `node --test tests/js/*.test.cjs` → 70/70 passed.
- `pint --test` passed. `artisan view:cache` and `view:clear` succeeded. `git diff --check` is clean (the appended CSS was normalized to LF).

## Not verified / risks for Codex

- The new MariaDB cases were written against the real services but never executed. These points are most likely to need a small fixture fix:
  - the supersession fixture pair (a copied `administrative_correction` notice, then the original updated to `superseded_by_correction`) against triggers or constraints;
  - staff sign-in into a department updated to `inactive`;
  - Owner `signInHttp` alongside the existing Owner service session (the same pattern as `FinanceDeliveryHttpTest`).
- No browser render was done (AR/EN at 390/768/1440, no-JS header with area + request form + actions, keyboard/menu behaviour). Enter in the head toolbar field relies on HTML implicit submission sending the default button's `name="view" value="all"`; this was not checked in a browser.
- Performance: the `files_ready` correlated subquery runs per listed row (at most 100), and the stage `CASE` filters are not index-backed. That is acceptable for current volumes; revisit if lists grow.
- `HeadVisaReviews::queue()` and `EmployeeVisaRequests::own()` are now used only by their existing domain tests. They are kept on purpose as the old read contracts.

ALL PATHS RELEASED.
