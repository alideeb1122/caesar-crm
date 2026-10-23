# V-FIN2c: financial tracking read screens

## Accepted, 2026-10-23

Exact source `5c3bc60cbb0fd3cbe317338e23840dfe7fcc8eda` (runtime `5b6761e`, subsequent change only the new pagination test). [General CI39918044404](https://github.com/alideeb1122/caesar-crm/actions/runs/39918044404) and [MariaDB39918044342](https://github.com/alideeb1122/caesar-crm/actions/runs/39918044342), job120296246660, completed SUCCESS on this SHA. Codex inspected actual logs: **9 HTTP tests / 470 assertions** at07:31:40Z initially and07:37:08Z after full rollback/recreation on2026-10-23UTC. All old gates passed, including sender17/646, attempts68/405, notification116/704, financeRoutes14/332, entry48/1654, headHTTP9/414, change46/1476 and changeHTTP10/548. These are actual MariaDB results, not local skips.

Accepted scope: purchasedVuexy read-only lists/details for active VISA heads within the notification's historical department and Owner across departments; server role/IDOR checks, search/status/event filters, list and independent recipient/attempt pagination, contextual navigation, translated safe causes, accurate partial/unknown/superseded states and AR/EN mobile rendering. No address-bearing access for employees/HR, no optimistic delivery or inbox receipt claim, and no send/retry button. Mail, attempts, notifications and business records are unchanged by reads; only standard session activity can change.

Claude implemented the majority of code/tests; Codex independently reviewed all bounded source/tests/workflow/UI and fixed the final test-only URL comparison. Earlier pre-CI review corrected fixture overrides and HR order and gave accepted recipients their own truthful copy. Initial5b6761e CI failed solely on parameter order, fixed without changing runtime or weakening expected path/query values. Full local gates were run once on identical production code:2294total681passed1613environment-skipped4595assertions60828ms; Node57/Pint/Blade/diff and42synthetic full-shell viewports passed. Final scoped test-only repair13total4passed9DBskipped59assertions453ms. All55old strict workflow commands preserved,2additive newHTTP filters; schema/rollback/oldtests/auth/sender unchanged. No additional Claude review loop for the single semantic test assertion. All delegate paths released, no task server/worker active; user-owned tools/ops remains untouched/untracked.

Next separate bounded delivery: persisted manual finance retry for authorized head/exceptional Owner, then failure/internal alert integration under D185–189, with idempotency/audit and no employee retry or personal Owner alert. Do not redo the accepted sender, storage or read screens. Broader request/correction/void financial producers and remaining visa lifecycle are still open. No hosting, live DB/account/SMTP or legacy changes. Fullvisa/Sheet stays قيد التنفيذ; conditional Owner recovery reminder not due. Final evidence documentation may be local-only after this tested source. Earlier candidate/checkpoint entries below are historical.

## First CI and test-only repair

Repair source `5c3bc60cbb0fd3cbe317338e23840dfe7fcc8eda` is pushed to the feature branch. GeneralCI39918044404 and MariaDB39918044342 are running; not accepted yet. Independent scoped13tests/4passed9DBenvironment-skipped59assertions453ms, scopedPint and diff pass. No additional Claude run or repeated full local suite for this test-only correction; final CI reruns the exact source. All delegate paths released, no task server active.

Source5b6761e: GeneralCI39917536793 SUCCESS; MariaDB39917536753/job120294411795 failed one assertion in9HTTPtests463assertions, not a runtime rejection. Actual previous-recipient link had correct values and scoped path but parameters were ordered `attempt_page=1&recipient_page=1`; the test expected the reverse. Codex independently checked the actual job log and changed only this new assertion to require exactly one previous link, exact parsed path and all sorted query keys/values, so behavior remains strict without depending on irrelevant parameter order. No runtime/UI/auth/schema or oldtest changes. Fresh exact-source strictCI still required; the prior full local result remains evidence for identical production code, not a new full rerun.

## Local candidate reviewed, 2026-10-23

Claude be0e2d1d implemented the majority of source/tests; initial31turn cap preserved partial work, continuation completed57reportedturns and bounded reviewdelta14turns, all paths released. Cumulative session reported4.467845USD, not the sum of resume reports. Codex independently reviewed all changed production source, new tests, routes/navigation, CSS, AR/EN copy and additive workflow filters. Review caught and fixed ignored fixture overrides, HR activation ordering, ambiguous inactive-head assertion and misleading all-recipient text under one accepted address. No production authentication or old tests changed to fit fixtures.

Independent full local PHP Intl/Zip256M:2294total,681passed,1613environment-skipped,4595assertions,60828ms; includes4new passing presentation tests and9new HTTP tests still skipped without MariaDB. Whole Pint, Node57/57, Blade cache/clear and diff passed. All55old strict workflow commands remain byte-identical/in-order; only2new HTTP filters, no rollback/schema/count changes. Synthetic render-only QA used14real Blade/shell pages across AR/EN, both roles, all list states, detail, empty and supersession at1440/390/320:42cases passed with real public assets/fonts/logo and no page overflow. Arabic390 long-address detail inspected. No application HTTP/auth bypass, real database or real users involved in synthetic QA; real authorization is not proven by this visual result.

Source commit/push feature and exact-source actual MariaDB initial/full recreation are next, preserving old gates. Do not accept local skips as database proof. No hosting/live DB/account/mail/legacy/toolsops changes; no manual retry/alert implementation in this read-only slice.

## Scope, 2026-10-23

Owner authorizes the next bounded delivery and explicitly assigns the majority implementation to Claude, with reduced Codex usage. Base `3454042`; accepted sender source `920a006` is not being rewritten. Claude owns the paths registered in `TASK_BOARD.md`; Codex owns documentation, independent review and acceptance. No concurrent source edits until release.

Read-only purchased Vuexy lists/details for active VISA department heads and Owner, using persisted finance notifications, recipients and attempts. Head scope is the notification's original department, not the creator's current membership. Owner can read all departments. Employees and HR cannot access recipient addresses or these screens, including direct URLs. Their existing permitted summary is unchanged in this slice.

- New paths: `/staff/finance/delivery` and `/owner/finance-delivery`, plus numeric notification detail routes.
- Native GET request-reference search and whitelisted status/event filters; default page size25, allowed10/25/50/100. Preserve validated filter context in navigation and language switch.
- Parent event/version/state/date/due time, recipient results and append-only attempt history. Bound child queries and avoid N+1 reads.
- Display safe translated failure causes, never raw SMTP output, payload JSON, storage keys or hashes.
- Delivered means accepted by SMTP, not confirmed in the recipient's inbox. Unknown is not eligible for automatic resend. Superseded parent state takes precedence over a stale recipient retry state.
- No mail, business writes, new schema, manual retry button, notification dispatch, scanner change, deployment or legacy integration. Standard existing session touch is permitted.

## UX and verification

Keep the existing approved light Vuexy shell, company colors, Arabic font and Tabler icons. Staff and Owner use these screens during office work on desktop or mobile. Status has text and an icon in addition to color. Long addresses wrap in LTR; small-screen layouts must not break the page or hide information. Native labeled controls, clear empty/refused/unavailable states and UTC times.

Claude runs focused new tests, scoped formatter, PHP syntax and Blade compilation only. Codex reviews the complete bounded diff, new tests and authorization paths, then runs full local gates once and a small synthetic AR/EN visual set. Only a source defect or changed final tree warrants repetition. Database skips are not acceptance; new HTTP tests must run on actual isolated MariaDB initially and after full recreation, preserving all old strict workflow commands and rollback targets.

Actual results, immutable source and remaining limitations will be recorded here after verification. The full visa and Sheet remain in progress; no Owner recovery reminder is due yet.
