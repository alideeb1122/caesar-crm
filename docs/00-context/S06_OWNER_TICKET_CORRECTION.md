# S-06-O1: Owner exceptional air-ticket correction

2026-10-27 implemented candidate, based on `de7c6f5` and accepted runtime `4ddbe65`. Claude159f6956 implemented the majority in two runs; the first reached its turn cap with partial runtime, the second completed the tests and released all paths. Codex owns independent review, gates and documentation. Ownership and allowed paths are in [TASK_BOARD](TASK_BOARD.md). Actual MariaDB acceptance is pending; no deployment.

## Approved scope

Sources: [reservations workflow](../01-planning/RESERVATIONS_WORKFLOW_SPEC.md), saved-ticket correction and Owner sections; [roles](../01-planning/ROLES_PERMISSIONS.md), Owner section; [accepted head correction](S06_TICKET_CORRECTION_UI.md). D-050/D-077/D-145/D-156/D-194 remain unchanged.

- Real current Owner session through an explicit exceptional correction path. No staff-session impersonation or request-selected privilege. Daily correction remains with the original department head; employees and HR gain no authority.
- Reachable read/list/detail/history and shared correction form in the purchased Vuexy shell, Arabic/English. The Owner does not create tickets or manage suppliers here.
- Required reason, stale/no-op handling and stable retry identity. Public ID, creator and original department remain immutable. Existing atomic revision/audit/outbox/financial notice and logical-file behavior are reused, not copied into a second write pipeline.
- Financial recipients and notice ownership come from the saved ticket's original department. No actual SMTP, live accounts/data, hosting or unscanned-file exception.

## Implementation and review

- `TicketCreatorAccess::asOwner` uses the real `OwnerSessions::transactionAsCurrent`. Explicit `TicketController::ownerIndex/ownerOptions/ownerShow/ownerEdit/ownerCorrect` wrappers select the Owner context; request parameters cannot select it. Existing staff wrappers keep their own authorization. Internal context flags share the current query/form/write bodies instead of duplicating them; even a direct service call with the Owner flag still requires a genuine Owner session. This follows the existing array/argument conventions rather than adding an unused policy framework.
- Five routes under `/owner/reservations/tickets`: list, active supplier options, detail and correction GET/POST. The existing Owner reservations workspace links to the list; there is no Owner creation or supplier-management route. The three ticket views reuse the existing form and choose their layout/routes from verified shell data. `OwnerController::presentation` is a pure shared shell-data extraction, not an authorization helper.
- Owner remains company-scoped as in the existing Owner policy; no new active-original-department restriction is invented. The head still requires its active current RESERVATIONS department. The Owner's real current active/prepared session is always required. The saved ticket's original department is locked for the write and supplies the frozen financial recipients.
- The ticket correction email intro is role-neutral in both languages; the frozen actual corrector identity remains displayed. Visa copy and delivery logic are unchanged. No schema change:54 migrations.
- Codex review found an invalid test fixture status `inactive` for users (the schema allows `suspended`, not `inactive`); fixed the fixture without weakening assertions. The first mobile render exposed a missing translation, fixed in Claude's second run. Codex also isolated the correction heading's reference on mobile using the existing ticket heading styles. No existing test was changed or weakened.

## Acceptance pending

Real MariaDB service and HTTP tests must prove role/session isolation, original identity, reason, replay/conflict/stale/no-op, rollback and frozen financial ownership. New strict gates run initially and after full recreation without changing previous SQL or rollback gates. Local database skips are not acceptance. Synthetic UI checks are not hosted-account proof.

Independent local selected PHP199tests:116passed/256assertions,83DBskips (including the9new tests), NOT database acceptance. Node26/26, touched-PHP Pint, Blade cache/clear, route list and diff checks passed. External prior-line verifier preserves every existing MariaDB gate/SQL/rollback. Synthetic actual Blade:40Owner states and40existing staff states at1440/768/390/320 inAR/EN,2noJS each; no overflow/page errors/missing bundled icons; Owner views have no staff action links. Four correction mail renders passed without SMTP. Final heading rerender is required before acceptance.

Owner void/archive, ground transport, reports, full-cycle hosted acceptance, actual scanner and deployment remain outside this card. Next after acceptance: ground transport and complete cycle testing. This card alone does not complete reservations.
