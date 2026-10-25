# Ticket create input — S-04-T2 and S-04-RF1

## Latest: full and partial refund input, 2026-10-25

S-04-RF1 extends the same `TicketInput::normalize` to `full_refund/partial_refund`; common payment/customer/supplier-ID/text/time validation is shared, not duplicated. The two refund amounts are required, nonnegative exact decimals. The result is supplier refund minus customer refund; output ordinary sale/cost is zero, fare mode is `total_only`, and lines are empty. Internal arithmetic reuses `TicketFares` with an explicitly documented operand mapping; ordinary sale/cost never leaks into refund output.

Refunds ignore retained ordinary mode/unit-rate/total/confirmation fields and return `loss_confirmed=false`. A negative refund result is accepted without the ordinary-ticket confirmation gate, following the explicit non-refund condition in the workflow and inspected legacy save handler. The planned model's less-specific negative-result wording is not used to widen that gate. Ordinary nonzero refund fields remain invalid and ordinary losses still require confirmation. Schema/command audit policy must preserve this distinction in the next card.

Refunds are independent input records: no original-ticket lookup or required parent, no PNR uniqueness rule. Unknown posted parent/profit/lines fields remain refused. Passenger names and counts are retained; missing/bad refund values use existing localized field errors. No additional translation keys or dependencies.

Claude1d94b030-67f4-4d78-89b0-99da1bf38b7a changed only the normalizer and its test file, completed and released ownership. Codex reviewed the full diff, replaced a literal-constant assertion with a zero-refund behavior case, and independently reran both input/fare suites:127 passed/166 assertions/no skips; changed-files Pint and diff whitespace passed. The106 existing cases remain. No DB/HTTP/UI/SMTP/full-CI or hosted acceptance claimed. No refund is saved or sent by this slice.

Next remains ticket/supplier schema with justified column lengths and real MariaDB tests, then form/create transaction and financial integration. Both refund operations must be included in those slices, not deferred out of the basic booking cycle.

## Original S-04-T2 scope and evidence

Implemented and verified locally, 2026-10-25; not an operational booking form. Depends on [fare calculations](S04_TICKET_FARES.md) and D-072 through D-076 in [decisions](DECISIONS.md).

`App\Reservations\TicketInput::normalize(array $input): array` validates ordinary `issued/change/split` input, returning canonical fields and server-computed `TicketFares` totals/lines. Field-keyed `ValidationException` messages resolve in Arabic and English. It accepts no client IDs, actor/department/status, computed profit or supplier snapshots.

- Payment `cash_payment/installment` is independent of customer type `cash_customer/agent_representative`. Cash requires `syria/erbil/uae`; installment discards a retained hidden location. An agency requires its own name without replacing an independently entered customer name. A regular customer requires its name and discards a hidden agent name.
- Passenger names remain one text field. PNR is case-preserved text, not checked for uniqueness. Supplier ID shape is checked, not existence or activity.
- Explicit `YYYY-MM-DDTHH:MM` Damascus time converts to UTC. Date-only, invalid calendar/time, suffixes and nonexistent local times fail; explicit midnight is accepted, never invented.
- Ordinary refunds are absent/zero only. Actual negative computed profit requires affirmative `loss_confirmed`; client profit is rejected. This is input confirmation, not a persisted loss audit or authorization.
- Inactive fare fields are not authoritative. Counts and amounts are checked before exact calculations; overflow maps to the localized `fares` error key.
- Text rejects invalid UTF-8, controls and bidi overrides. Codex review corrected overbroad format-character rejection so legitimate ZWJ/ZWNJ name joiners survive; regression also checks that appending a bidi override still fails.

## Evidence

Claude4be8e4a8-c341-4f96-9748-4f87f66adcec implemented only `app/Reservations/TicketInput.php`, `tests/Unit/TicketInputTest.php`, `lang/ar/reservation_ticket.php`, `lang/en/reservation_ticket.php`, then exited and released ownership. Codex reviewed all four files and added the name-joiner correction/test after release.

Independent PHP8.4 verification: `vendor/bin/phpunit tests/Unit/TicketInputTest.php tests/Unit/TicketFaresTest.php` passed106 tests/141 assertions/no skips; changed-files `vendor/bin/pint --test` and `git diff --check` passed. No mocks, database operation, old-test weakening or application-wide CI claim. The original Claude run reported105 tests before the review correction.

## Limits and next slice

No HTTP entry point, form, ticket/supplier schema, persistence, attachments, refund branch, finance sender or deployment. Column-backed name/PNR/notes length limits must be resolved from reference evidence in the schema card before exposing an endpoint. Supplier activity, atomic identity/version/loss audit and authorization belong to the future create transaction. No visa-only file exception or visa initial approval is inherited.

Next: bounded ticket/supplier schema card with documented lengths and real MariaDB round-trip tests; then wire the ordinary-ticket form and create transaction. Do not call the current input foundation a ready booking workflow.

## Department activation

Current implementation `Departments::activateForOwner` and the Owner department activation route confirm that the Owner activates a department with a reason. It requires an active assigned head who completed password change and verified recovery email. This administrative activation does not implement booking screens: the current staff operational summary is still visa-specific. No department or account was changed in this task; wait for the wired release before live booking acceptance.
