# V-FIN2c: financial tracking read screens

## First CI and test-only repair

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
