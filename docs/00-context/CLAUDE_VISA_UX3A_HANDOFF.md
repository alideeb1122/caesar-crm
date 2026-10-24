# V-UX3a handoff (Claude implementation → Codex review), 2026-10-24

Status: implemented locally and **not accepted**. Base a06a07d, runtime546f628. Nothing committed, staged, pushed or deployed. V-UX3b was not started. tools/ops was not read or touched. Canonical docs (TASK_BOARD/PROJECT_STATE/DECISIONS) were left to Codex.

## Root causes found

1. **Detail washed out or misaligned.** Labels (`dt`) and values (`dd`) used the same pale body colour, and every value had `dir="auto"`, so amounts, dates, phone and currency picked their direction from whatever text came first. `overflow-wrap: anywhere` broke long names one letter at a time. Request, customer and financial values were all in one flat list.
2. **Profit.** It was only a signed number on the create form (exact BigInt). It was missing from correction and change forms and from both detail pages, and a loss was shown only by a minus sign.
3. **Supplier.** It was optional everywhere. `VisaRequestInput::normalize` is shared with entry correction and change, so a blanket rule there would have broken historical records.
4. **Transport on return correction.** The read-only context listed every unselected `VisaRequestInput::FIELDS` entry, so a visa request showed empty Departure/Destination rows. If the head selected only the service, nothing explained that a change of the route requirement would be refused for the unreturned route fields. The change page context had the same problem.
   - **Not fixed (outside my paths):** the head return form `resources/views/visa/reviews/_select.blade.php` offers `transport_from` and `transport_to` for every request. If a head ticks them on a visa request, the employee gets editable route inputs.
5. **Ground transport hard to find on create.** It is an existing service with `requires_transport_route`. The in-place service list never showed the route flag that `options()` already returns, and no text explained "Service → country → transport service".
6. **Stale copy.**
   - `finance_recipients.not_sending` and `empty_warning` said delivery was not connected. In fact the `request` and `approved_change` events are sent (`FinanceNotifications::SENDABLE`).
   - `pending_help` and `staff_ready_help`, plus `visa_review_ui` and `visa_change_ui` `queue_help`/`not_ready`, ignored the D-254 Staging-only per-file release.

## Changes (all within V-UX3a owned paths)

- `app/Visa/VisaRequestCreation.php`: new `requireSupplier()`. It runs only when no completed prior command exists, after `catalog->lock()`, before number reservation or staging. Error key `supplier_id`. `VisaRequestInput` is unchanged.
- Shared record partial `resources/views/visa/requests/_record.blade.php`, used by `show.blade.php` and `reviews/_details.blade.php`:
  - Request, Customer, Payment and amounts, and Notes groups.
  - Values isolated with `<bdi>`: amounts, date and phone left-to-right; names `auto`.
  - Amounts shown with their currency.
  - Profit derived exactly in integer thousandths, with a loss sentence and danger colour.
  - Route rows only when the route snapshot is set.
- `resources/views/visa/requests/_profit.blade.php` and the new `public/js/visa-request-profit.js`:
  - Profit display moved out of `visa-request-form.js` and shared by create, correction (when sale or cost is selected) and change (financial group).
  - Unselected amounts and currency come from read-only `data-fixed-*` context values.
  - A loss shows a worded warning with the amount isolated in a left-to-right `bdi`; saving is never blocked.
  - Nothing is posted (`data-profit>—</output>` contract kept).
- `form.blade.php`, `_combo.blade.php`, `_fallback.blade.php`, `visa-request-choices.js`:
  - The other-supplier field is `required` while no catalog supplier is chosen (server-rendered and JS).
  - Supplier badge reads "Required: listed or other name" on create only; correction and change keep "Optional".
  - Added `transport_help` text.
  - The service mode help names transport.
  - Route services are marked "Requires departure and destination" in the in-place list (`messages.route`, from real `route` data only).
- `correction.blade.php`, `change.blade.php`:
  - No empty route rows when the stored pair is empty.
  - A route note appears when the service (or mode/country with a recorded route) is editable but the route fields are not.
  - Profit preview added. Selected-field posting and naming are unchanged.
- `public/css/visa-request.css`:
  - Scoped `.visa-request-facts` and `.visa-request-group-title`: label/value rows at 576px and up, stacked below.
  - Values use the heading colour; dd wraps with `break-word` (no letter breaking).
  - RTL alignment for English names.
  - No global theme, colour token or font change.
- Lang AR/EN:
  - `visa_request`: `supplier_required`.
  - `visa_request_ui`: supplier/transport/loss/detail-group keys, `pending_help`, `staff_ready_help`, `mode_help.service`, `custom_supplier_help`.
  - `visa_review_ui`: `route_not_returned`, `queue_help`, `not_ready`.
  - `visa_change_ui`: `route_not_selected`, `queue_help`, `not_ready`.
  - `finance_recipients`: `not_sending`, `empty_warning`.

## Tests

### New tests

- `tests/Unit/VisaRequestUx3aViewsTest.php`: 5 tests × AR/EN, no DB.
- `tests/js/visa-request-profit.test.cjs`: 3 tests (moved exact-arithmetic test plus loss and fixed-context tests).
- `tests/js/visa-request-choices.test.cjs`: 2 new tests (required other supplier; route marker and route fields).
- `VisaRequestCreationTest::test_v_ux3a_new_request_needs_a_supplier_while_a_completed_supplierless_replay_still_replays`:
  - Refuses a create with no supplier, or with a blank other-name, with no row, number or file side effects.
  - Accepts the other-name escape.
  - Replays a completed command whose recorded payload hash lacks a supplier. The test simulates it by setting that hash via reflection on `payloadHash`.
  - This class is already in both MariaDB workflow filters, so no CI edit was made.

### Local results

| Check | Result |
|---|---|
| PHPUnit, non-DB (`VisaRequestUx3aViewsTest`, `VisaReviewViewsTest`, `VisaRequestPresentationTest`, `VisaRequestInputTest`, `FinanceRecipientsViewsTest`, `FinanceMailPresentationTest`) | 136 passed / 666 assertions |
| PHPUnit, DB-backed (`VisaRequestCreation`, `VisaRequestHttp`, `VisaEntryResubmitHttp`, `VisaChangeProposalHttp`, `EmployeeVisaRequests`, `VisaBasicFilesSchema`, `VisaBasicFiles`, `VisaInitialApproval`, `VisaReviewHttp`, `FinanceRoutesHttp`) | 79 **skipped**, none run (no local MariaDB) |
| `node --test tests/js/*.test.cjs` | 69/69 pass |
| `pint --test` | pass |
| `artisan view:cache` | ok, then cleared |

The 79 skipped tests are **not acceptance**.

### Old test edits and why

1. `tests/js/visa-request-form.test.cjs`: the profit test and its amount fixture were moved, assertions verbatim, to `visa-request-profit.test.cjs`, because the code moved to `visa-request-profit.js`.
2. `tests/js/visa-request-choices.test.cjs`: `page()` gained an optional `route` message, off by default, so existing scenarios are unchanged.
3. Seven valid NEW-create fixtures lacked a supplier and would now be refused. Each got only `'custom_supplier_name' => 'مورد خارجي'` (synthetic). No assertion was changed.
   - `VisaRequestHttpTest::fields()`: default changed from `''`. The one test that sends `supplier_id` already unsets it.
   - `EmployeeVisaRequestsTest`, line 89.
   - `VisaBasicFilesSchemaTest`, lines 56 and 67.
   - `VisaBasicFilesTest::request()`.
   - `VisaInitialApprovalTest`, line 166.
   - `VisaReviewHttpTest`, line 119.
4. Deliberately **not** changed: `VisaRequestInputTest::valid()`. Its normalization scenarios (custom null; managed plus custom conflict) must stay supplier-less.
5. The remaining create fixtures already pass `catalog['supplier']`: `VisaRequestCreationTest::input()`, Finance*, `VisaChangeRequests`, `VisaChangeReviewHttp`, `VisaEntryCorrection`. `VisaRequestCreationTest` line 318 still expects `country_id`, because the catalog lock runs before the supplier check.

## Not verified

- Every MariaDB behaviour: supplier refusal and replay, the HTTP create path with adapted fixtures, correction and change saves. Codex should run the exact-source MariaDB gates.
- AR/EN rendering at 390, 768 and 1440 px, contrast and long-name wrapping in a real browser.
- The finance copy statement "approval refused while recipients are missing" for approved changes was inferred from `FinanceNotifications::recipients()` throwing `visa_change.finance_recipients_missing` during approval. Codex should confirm.

## Remaining / next queue

- **V-UX3a follow-up (needs path assignment):** `visa/reviews/_select.blade.php` should not offer Departure/Destination for a request without a route unless the service is also returned (head side of item 4).
- Domain messages `visa_entry.not_ready` and `visa_change.not_ready` (not owned) still say "not passed scanning" without the D-254 release.
- V-UX3b (workspaces, returned/resubmitted visibility, search and filters) was not started.

ALL PATHS RELEASED.
