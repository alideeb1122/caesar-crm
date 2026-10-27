# S-06-U1 — Head ticket correction form and files

2026-10-27 candidate based on `6eaee7f` / accepted backend `ebca621`. Claude session `5792ef0e-4d08-434e-b1c3-1b0c7f2283b5` implemented the majority in two bounded runs and released all runtime ownership. Codex reviewed code/tests and fixed fixture mistakes, missing bundled icon, no-op error targeting and truthful scan-state badges. No active writer. Real MariaDB acceptance is pending.

## Scope and contracts

References: [accepted backend](S06_TICKET_CORRECTION.md), [reservations workflow](../01-planning/RESERVATIONS_WORKFLOW_SPEC.md), D-050/D-077/D-091/D-145/D-156/D-194 and Vuexy D-246.

- `GET /staff/reservations/tickets/{publicId}/correct` reuses the existing creation Blade and financial component; corresponding POST applies `TicketCorrection`. Prepared active RESERVATIONS head of the original department only. Employee creator, HR and other roles cannot correct; out-of-department records are not found. Owner exceptional correction remains separate, not silently granted through the staff route.
- Prefilled Damascus flight time, scalar/fare values, original supplier even if inactive, immutable number/version, required reason, explicit no-op/stale errors and 303 success. Validation re-renders the attempted key/version/values/reason/removals; unknown outcome is503 and never reported as success. No personal input is flashed, logged or sent in supplier-search URLs. Both create/edit use one supplier-picker path.
- Optional new native file batches with combined retained/new count1–10 and existing size/type/content checks. Removal is logical and timestamped; old bytes/storage keys/hashes/metadata are retained. New uploads remain pending_scan. Replay is checked before stale/removal checks and staging; commit-uncertain cleanup conservatively retains new bytes. Foreign, duplicate, malformed and already-removed IDs refuse new commands. Failed saves discard only invocation-owned staged bytes. Attachment-only changes create a real revision/financial notice.
- Earlier financial payloads and frozen file sets remain unchanged. New notices freeze the active new set, names before/after and currencies on both sides of every amount comparison. Historical removed files require strict timestamp/hash/ownership/private-byte checks AND a real removing revision whose before snapshot saw that file available and after snapshot omitted it, same actor/ticket/removal time. A quarantined or pending file cannot regain sendability by being marked removed; later scan findings still block it. Visa readiness rules are unchanged.
- Revision file snapshots add `scan_status` beside `id` and `name`, no hashes or paths; migration count remains54. Both sender/preparation use the same proof expression. Older revisions without proof safely hold removed files; prior application code had no file-removal path.
- Head-only history25/page shows reason, actor/time, versions and readable before/after rows. Employees see their own current ticket/version without correction/history controls or recipient addresses. Scan badges reflect actual stored state; no new download/scanner route or unscanned test exception.

## Verification and review

- Independent selected PHP:116pass/256assertions,47DBskips before the extra scan-badge fixture; local database skips are NOT acceptance. Real MariaDB new HTTP/backend gates run initially and after full recreation, all previous54 gates/SQL/rollback offsets preserved by an external line verifier.
- Node26/26: form/finance/menu, including retained+new count. Pint, Blade cache/clear and diff checks passed. Full local PHP is deliberately not acceptance due the unrelated Windows ZIP child warning documented in the backend report; Linux GeneralCI is required.
- Synthetic actual Blade/browser:40states acrossAR/EN and1440/768/390/320,2noJS, saved/new combined bounds and protocol separation, no page errors/overflow/missing bundled icons. Arabic mobile visually inspected. These are fixture renders, not hosted-account/database proof; final rerun follows final source.
- Review corrections: `tabler-edit` is absent from the checked-in icon subset, replaced with existing settings icon; currency fixtureEUR changed to allowedAED; protocol override fixture uses `array_replace`, not union; proof idempotency key removes underscore; HTTP HR case uses real HR role. No assertions/constraints weakened.
- Delegation boundary caveat: implementer reported a recursive repository path search that may have enumerated tools/ops, contrary to the brief. It reported no content read or change there. Codex did not repeat that search or stage that path; pre-existing dirty/untracked items remain preserved. Do not claim complete boundary compliance for that run.

## Still outside this card

Owner exceptional correction, ground transport, full-cycle/hosted acceptance, deployment/live DDL/accounts/SMTP and malware scanning remain unimplemented or unactivated here. No fake clean state or reservations unscanned-file override. Next: accept this form/file workflow on strict MariaDB, then the remaining Owner exception and ground-transport workflow, followed by complete hosted testing.
