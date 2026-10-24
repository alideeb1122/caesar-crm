# Visa Staging feedback, 2026-10-24

Status: V-UX3a and V-UX3b source accepted; hosting deployment and authenticated user acceptance still pending (see latest evidence below). Last confirmed deployed runtime546f628, local documentation baselinea06a07d. Screenshots/user reports are reproduction leads, not proof of a technical cause. No hosting changes in this work package.

## Final V-UX3b acceptance, 2026-10-24

- Accepted exact runtime source: `6a703ed2533a918147505e8108c04c1639d71cd6`, pushed to `feature/s03-visa-catalog-management`.
- General CI [40120473565](https://github.com/alideeb1122/caesar-crm/actions/runs/40120473565) and actual MariaDB [40120473603](https://github.com/alideeb1122/caesar-crm/actions/runs/40120473603), job120950710175: **SUCCESS**, API-confirmed for this full source SHA. All prior gates, isolated rollbacks and full rollback/recreation passed. The review HTTP gate (VisaReviewHttpTest / VisaEntryResubmitHttpTest / six new VisaWorkspaceHttpTest cases) passed **15tests/793assertions** initially at18:25:43Z and after full recreation at18:32:13Z, with fail-on-skipped/warning enabled. The distinct15/607 gate in the same log is not this gate.
- Candidate139535f's real Arabic/ASCII collation failure and inactive-employee fixture mistake were repaired, not hidden by skipping tests. Follow-up6a703ed asserts the existing exact rejected-credentials response; no login policy changed. No migration, command, sender or role-policy change.
- Independent visual evidence:120synthetic renders, AR/EN,1440/768/390/320; page/table overflow, missing icons, loss readability and JS errors checked. Eight native/no-JS pages and three Enter-submit destinations passed. Final desktop head list and Owner320no-JS screenshots inspected. Subsequent queue-vs-all copy change has separate final bilingual view coverage (46tests/403assertions). These are not authenticated user/browser workflow acceptance.
- Local full-run limitations remain honestly recorded below:128M memory exhaustion, then699passed/1747DBskipped/one pre-existing Windows duplicate-zip child failure. **Linux CI full suite passed**; local skipped DB tests were not used as acceptance. Node70/Pint/Blade/diff passed.

### Verified local package

- GitHub artifact12571301528, `crm-release-push-6a703ed2533a918147505e8108c04c1639d71cd6`, from successful General CI.
- Local directory: `C:/Users/DELL/Documents/Codex/2026-09-09/new-chat/outputs/visa-ux3-6a703ed`.
- `bundle.zip`:13777435bytes, SHA256 `a97a8f51c988c2a2184664540d9eebdf79da5ccc13c450947bf16a41d886ce93`.
- `manifest.json` SHA256 `7c82944d5b33ff79408998be58abdcefbd4f11d0b8cb2d75fc01ca404a2f5cb8`; source and byte count verified against downloaded bundle; composer lock unchanged.
- Standard `tools/deploy/check-bundle.php` extracted into new local private scratch successfully. Independently matched all47runtime files changed since deployed546f628 against the clean accepted source. No `.env` or unrelated `tools/ops` in extracted bundle; no new migration paths.
- **Not uploaded or activated.** Before hosting action: fresh current/release/rollback/cPanel account File Usage preflight; preserve current/rollback/archives and private env. No blind cleanup or migration rerun. Use approved deployment protocol, then user tests employee → return/correct → head decision/approval → finance delivery/inbox and transport cases. D254 per-file Staging-only exception and D255 head approval remain unchanged; scanner deferred, full visa and Sheet not closed.

The candidate-era entries below remain chronological evidence; this final acceptance supersedes their pending-source wording, not their live-acceptance limitations.

## Acceptance queue

1. Repair request detail alignment/contrast and mixed Arabic/English/numeric reading order, including narrow screens and long names, retaining purchased Vuexy and IBM Plex Sans Arabic.
2. Replace empty head and employee workspaces with useful scoped real request summaries and actionable queues. Remove obsolete visa-not-linked copy, but do not imply bookings/attendance are implemented.
3. Show a clear textual/icon loss warning when cost exceeds sale, including currency and derived profit. Negative profit remains allowed; no new loss prohibition.
4. Require a supplier on NEW visa requests: active catalogue supplier or existing custom-supplier-name option. Preserve historical missing suppliers and completed same-key replay; do not silently backfill historical data or make unrelated historical correction impossible.
5. Employee sees returned request/reason/action without opening each request; head sees correction resubmitted/awaiting review. Use real current review state, separate from business status submitted, with permission-scoped counts/lists.
6. Request search must work in requests, not only navigation. Head only own department, Owner within existing exceptional/read permissions, employee only own. Functional filters with real result counts/reset/pagination; do not leak customer/passport/recipient data across permissions.
7. Correct transport field visibility in returned correction: only fields selected by head editable, other values read-only, no irrelevant transport inputs. Creation clearly explains existing transport through service choice and country/service catalogue requirements. Do not fabricate transport services or change visa/service domain modes.
8. Review related stale financial-recipient and attachment explanatory copy against implemented D254/D255; no change to SMTP, scanner or production safety rules.

Historical earlier feedback (catalogue wrapping/action affordances, searchable supplier/countries, branded mail) was implemented before this baseline. Re-test relevant surfaces; fix evidenced regressions without assuming those old items remain unimplemented.

## Safety and evidence

- No migrations or role/permission policy expansion planned. D254 stays explicit per-file Staging-only unscanned release, D255 initial head approval before finance, immutable history/idempotency remain.
- No real account, recovery email, request or mail writes; no tests against hosted database. Legacy D:/visa, D:/RES and D:/دوام read-only references only. tools/ops forbidden.
- V-UX3a form/detail first, V-UX3b workspaces/search next, each separately reviewed. Exact scope/ownership in TASK_BOARD.md. No claim that full visa, finance inbox acceptance or Sheet is complete.
- Required verification: focused PHPUnit/JS regressions, actual MariaDB for DB behavior, final full gates, AR/EN desktop/mobile renders and deployment artifact pins only after acceptance.

## V-UX3a candidate and independent review

Accepted source8e0d62f3c6e9f86e35a43f3de22695d70c4042df: GeneralCI40080846371 and actual MariaDB40080846378/job120833904730 both SUCCESS, including all prior gates and full recreation. Final revised contrast repeat also passed40synthetic renders with no overflow/JSerrors; inspected employee detail390/1440 screenshots. LocalJS70pass, targeted188/124pass/64DBskip/558assertions, Pint/Blade/diffpass; local skips were not used as DB acceptance. No deployment. The candidate-era statements below are chronological evidence, superseded by this accepted source status.

Claude sessionab1d6703 supplied the majority implementation and released all paths; [implementation handoff](CLAUDE_VISA_UX3A_HANDOFF.md) distinguishes claims and DB skips. Codex reviewed production/test changes, preserved all existing assertions, scoped native supplier-required policy explicitly to creation, and deepened warning/section-heading text using existing Vuexy emphasis tokens. Confirmed `FinanceNotifications::recipients()` rejects empty recipients for request and approved_change, so revised recipient copy is accurate. Updated remaining domain readiness messages without changing scanner or release behavior.

Independent local targeted tests:188cases,124passed,64MariaDBskipped,558assertions. JS70/70, Pint, Blade cache/clear and git diff check passed.40synthetic browser renders (AR/EN,1440/768/390/320) passed before final contrast refinement; final repeat recorded separately. These are not authenticated workflow or actual database acceptance.

The preceding candidate-era follow-up is now implemented in V-UX3b: contextual native route-field group, without changing head-selected-only command enforcement. Workspace/search/filters source acceptance is tracked below; the older pending statements do not override it.

## V-UX3b candidate review

Claude session ef499d5e completed (75-turn cap then29-turn close, reported cumulative7.5525508USD); all paths released. [Handoff and local claims](CLAUDE_VISA_UX3B_HANDOFF.md). Codex independently reviewed every production/test/workflow delta. Role-scoped reads use fresh employee/head/Owner guards; closed history is excluded by active guards, approved stage comes from the initial notice, superseded notices are not counted as delivered. Literal passport search, validated filter sizes/IDs/pages and scoped selected-choice recovery were repaired by Claude during review. Existing queue/readiness, commands, migrations and all old CI gates are retained.

Codex accepted the additive CSS placement deviation after review, and corrected absent icons (file-search/edit), ambiguous search/count/queue/superseded copy, scoped stage badge contrast/wrapping, narrow no-JS toolbar search and wrapping of request IDs/dates. Initial120synthetic AR/EN renders at1440/768/390/320 plus8no-JS and3native Enter destinations passed; final mobile/table refinements are being rechecked. Synthetic renders are not authenticated DB/workflow evidence.

Independent full local attempt first hit PHP128M memory exhaustion in the existing oversized release-bundle test. Rerun with512M:2447tests/699passed/1747MariaDBskipped/5011assertions, one existing Windows-only child command fails because extension=zip loads an already loaded extension. No assertion was relaxed and no environment/source fix was invented. Node70pass; Pint/Blade compilation passed; final focused view44tests/395assertions passed. Actual MariaDB and Linux full-suite CI must pass before source acceptance. No new deployment, live account/mail writes or full visa/finance inbox/Sheet acceptance.

Candidate139535ffa39a1b0b9209e1bb3956b9b7a4aac005: GeneralCI40120087683 SUCCESS (Linux full suite and production bundle); MariaDB40120087679/job120949543602 failed in the new review HTTP gate:15tests/762assertions/two failures. Real defect: Arabic search LIKE against ascii_bin public_id caused collation1267. Repair skips that impossible ASCII-ID comparison for non-ASCII terms, leaving literal UTF8 name/raw-passport search and normalized ASCII passport lookup unchanged. Fixture defect: an inactive-department employee was expected to sign in, contrary to existing StaffScope. Repair uses the prepared head waiting workspace and additionally asserts employee login rejection; no authorization policy changed or checks weakened. Also added queue-vs-all help text with bilingual render regression. Final view46/403pass; scoped13/7pass/6DBskip/39assertions and Pint/diffpass. Exact-source repeat pending.

Final revised visual repeat passed120renders/AR+EN/1440,768,390,320, no page or table overflow/missing icons/JS errors;8no-JS pages and3native Enter destinations passed. Inspected final head desktop list and Owner320no-JS screenshots. Later queue-vs-all copy is separately covered by the46view tests; not a new authenticated browser acceptance claim.
