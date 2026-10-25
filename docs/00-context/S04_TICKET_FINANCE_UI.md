# S-04-U1 — ticket operation and finance input component

Implemented and verified locally, 2026-10-25. A component for the future create form, not a complete booking screen, route or saved record. Use one instance per page; it has stable `ticket-*` IDs. Existing Vuexy styling and design remain unchanged.

## Source fidelity and behavior

The operation choices match `D:/RES/reservations_upload_pack/employee/new_ticket.php:160` through165 exactly in English and order: Issued, Change, Full Refund, Partial Refund, Split. Arabic labels retain those English names in parentheses. These are operation types, not lifecycle states.

`x-reservation-ticket-finance` accepts a submitted-values array and the shared error bag. It renders operation/currency, passenger counts, direct totals or category unit fares, refund amounts and result preview. It has no form, save button, route or supplier chooser. It escapes invalid old values and links field errors to controls. No calculated profit or lines are submitted.

Preview arithmetic uses exact BigInt thousandths with checked category products and sums. Ordinary issued/change/split losses display words, an isolated amount and currency, an icon and a required confirmation checkbox. Changing a financial source resets that confirmation; the initial restored render may preserve a submitted one. Positive/invalid results clear stale warnings. Raw negative amounts are invalid, not permitted sale/cost values. Refund results use supplier minus customer, may be negative, and never require the ordinary confirmation.

JavaScript disables/hides inactive fieldsets without trusting their stale values. Without JavaScript all branches and server-error confirmation remain reachable; dynamic preview is unavailable and the server normalizer remains authoritative. The full create form must preserve that server contract when wired. No schema, account, DB, SMTP or hosting change.

## Review and verification

Claude session5b7b62e9-04df-4a15-884b-0c0839d77be2 wrote the six scoped files but reached the7minute watchdog before a final report or verified gates. The relay terminated its process tree and returned timeout, not success. Codex reviewed the complete new files and translation delta, then completed verification rather than treating the timeout as acceptance.

Review corrections: require valid passenger counts before refund preview too; reject trailing-newline numeric matches rather than JavaScript's permissive end anchor; remove an unused test helper; use the actually bundled `tabler-alert-circle` icon; use Vuexy `text-danger-emphasis` for readable warning/result contrast. Added a refund-count regression and newline boundary cases. No prior test file was weakened.

Final independent gates: PHP input/fare/component suites135 passed/433 assertions/no skips; Node component suite8 passed; JS syntax, modified-PHP Pint, Blade cache/clear and diff whitespace checks passed. Local isolated rendering:24scenarios (3states ×2locales ×4widths1440/768/390/320), plus2no-JS mobile views. No JS errors, missing licensed icons, page overflow, or loss-warning contrast below4.5. Interactions checked native confirmation validity, resets, malformed negative input, maximum monetary values, and refund branch disabling. Fresh AR390 and EN1440 screenshots inspected; AR390 rechecked after icon/color correction. Fixtures contain no account sessions, saved data or mail, and are not live acceptance evidence.

## Next

Resolve ticket/supplier schema and column-backed validation with real MariaDB tests, then compose the complete form and transactional save, files and financial event. Include both refund operations. This component is not exposed by any HTTP endpoint yet and was not uploaded. Existing negative-result server confirmation in `TicketInput` remains authoritative and still needs audit in the future create transaction.
