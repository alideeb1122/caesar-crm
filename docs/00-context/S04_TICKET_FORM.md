# S-04-U2 — Air ticket form and private files

Status: accepted on exact runtime source `8c35df0dcf95afce5c5b1d92f9ff37a104f87d5b`. Not deployed.

## Scope

Claude session `ea920f18-8828-43c6-8da4-ff4f3c3b2186` implemented the majority, then a bounded review delta. Both runs finished; no implementer owns paths now. Codex independently reviewed the implementation, corrected paging, signed detail results, error focus, RTL table containment and the attachment constraint fixture, and extended authorization/browser coverage.

- Employee/head creation, per-category or total fares, ordinary loss confirmation, independent full/partial refunds. D-091 remains: the reservations head creates; no visa initial-approval workflow was copied.
- In-place active supplier search, 25 per page with next/previous and current-selection retention; no-JS GET search. Head can add a normalized unique supplier. Editing/deactivation remains outside this card.
- Native repeated file batches, total 1–10 files, 10 MiB each, JPG/JPEG/PNG/WEBP/PDF content/extension checks. This is not malware scanning.
- Migration 52 stores real ticket/uploader references and private metadata. Runtime writes only `pending_scan`; no file-serving route or clean claim, and no extension of Visa's staging exception.
- Atomic ticket/lines/metadata/command/audit/outbox, ordered file digest for replay, owned-copy cleanup after rollback/losing concurrent save. Ambiguous commit keeps bytes conservatively; retention is not a completed orphan-reconciliation mechanism.
- Actual scoped lists and detail: employee own department/own creator, head own department. Functional text/operation filtering. Booking header uses its own list action/label, not a passport/Visa search.
- POST validation preserves scalar input/key in the response, not personal input in the session. Files must be reselected. Uncertain outcomes are not reported as successful saves.

## Verification checkpoint

- Local PHP: 158 passed / 509 assertions, 51 MariaDB-dependent tests skipped. Skips are not acceptance evidence.
- Form Node: 10 passed. Existing finance/menu Node: 15 passed. Existing presentation PHP: 13 / 393 assertions.
- Scoped Pint, Blade cache/clear and diff whitespace checks passed.
- Synthetic browser harness outside repository: 40 states (5 screens × AR/EN × 1440/768/390/320), two no-JS views passed. Uses rendered actual Blade/assets with synthetic data and a mock supplier lookup; not proof of accounts, persistence, delivery, hosting or database behavior. Native-batch selection/removal/combined-limit, next/previous supplier pages, selection retention, error focus, duplicate-submit and pageshow reset also passed. AR desktop and AR mobile detail / EN desktop list visually inspected.
- [General CI 40301674381](https://github.com/alideeb1122/caesar-crm/actions/runs/40301674381) and [MariaDB 40301674304](https://github.com/alideeb1122/caesar-crm/actions/runs/40301674304), job `121500808539`, both SUCCESS on the exact source above. Strict new suite: 32 tests / 477 assertions initially and after full recreation; isolated migration-52 rollback/recreation: 2 schema tests / 47 assertions. Creation: 37 / 914 three passes; base reservation schema: 87 / 726 three passes. All existing identity/Visa/finance gates and isolated/full rollback/recreation passed, with no skipped tests or warnings in the strict gates.
- First candidate `9ae068d` passed General PHP quality/secret gates and the creation suite (37 / 914) on real MariaDB, but the new strict suite failed one fixture: Laravel trims an edge U+3164 before validation, so it reached the controller as an ordinary name. The fixture now uses an embedded filler to exercise the same 422 refusal without changing production normalization or weakening the assertion. Run `40301198736`, job `121499230815`, is not acceptance evidence.

## Not completed by this card

No hosting upload, live migrations, account changes, SMTP actions, actual financial producer/delivery, correction lifecycle, ground transport or malware scanner. The `air_ticket.created` outbox intent is not a financial-delivery success. Next: accepted creation slice, then the approved financial/correction workflow in bounded cards.

Deployment preflight must verify actual PHP upload/post limits and private-storage capacity against the promised maximum (ten 10-MiB files plus form overhead). This card did not inspect or change hosted PHP settings.
