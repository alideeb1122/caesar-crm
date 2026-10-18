# S-03 V2-c: employee request screens

## FINAL acceptance, 2026-10-18

Runtime source **ce0b9b3c765856f8298b811e13dd1093e31f9941**, feature/s03-visa-catalog-management, pushed/no PR/merge/deployment. CI39119500476 and MariaDB39119500437/job117652018245 **SUCCESS**. New employee service+HTTP18cases/577assertions pass three times (initial, isolated backend rollback/recreation, full recreation). Existing backend101/976, request schema136/758, catalog78/1183 and all identity/session/email/recovery/rollback gates remain green; aggregate556/8524 initial+full. No CI skips or weakened gates. Initial failed5fe1fc7 is superseded by the exact corrected source, not accepted retroactively.

Independent local gates and72syntheticbrowser renders/actual browser network-boundary checks above repeated successfully after correction. Claude corrective readonly ACCEPT limited to current source contents, Codex actual diff review. No active writer; all paths released; task-owned synthetic PHP8821 helper stopped. User-owned tools/ops untouched. This accepts only employee creation/private pending files/own list+detail/real timeline, not head decisions/scanner/finance/fullvisa or hosted parity. No production/staging/account/mail/legacy writes. Next: independently register bounded department-head review flow against agreed rules and purchased Vuexy. Sheet visa remains قيد التنفيذ; Owner recovery reminder still waits for FULL visa closure. Final evidence docs commit follows runtime locally only.

## Codex reviewed candidate, 2026-10-18

Exact-source CI39116983899 passed for5fe1fc7, but MariaDB39116983898 failed the initial18-case UI gate (9failures). Root cause: multipart test-client FileBag extraction leaves attachments=[] in the body; controller must remove this exact protocol envelope without accepting nonempty text masquerading as files. Corrected with explicit nonempty-body rejection regression. Inactive-department session correctly redirects to login before controller authorization; HTTP test now expects that exact redirect only for that fixture, preserving HR/nonVISA403 and zero-write assertions. AR/EN copy distinguishes local saving from dispatch and explicitly identifies the disconnected scanner. Claude targeted readonly corrective review ACCEPT, limited to current source sections (no shell/diff available); Codex independently checked actual diff. Local fullPHP1723/616passed/1107skipped/3978assertions, Node36, Pint and Blade gates pass again. New exact-source MariaDB remains required; no acceptance or deployment from these local passes.

Implemented locally: EmployeeVisaRequests scoped reads, VisaRequestController/index-create-store-show routes, original Vuexy selection/form/own-list/detail and actual timeline AR/EN, private metadata only, native multipart and real-byte progressive upload. D094 page sizes and GET catalog selection before personal data; no POST draft or schema/backend mutation. Current CI is still required before acceptance.

Claude8ea1e691 implemented, then corrected seven review findings; Codex independently reviewed every runtime/view/test file, fixed inactive test fixtures that accidentally used array union instead of overrides, added HR/nonVISA/inactive-department HTTP cases and same-account new-session/old-command-key replay case. Unsupported icon names remapped to existing licensed masks; RTL currency select and responsive choices layout corrected. Shared generic summary and expiry navigation seams are presentation-only; server checks unchanged. Explicit renewal updates all same-page CSRF protocol inputs and meta (including logout), never request key, values or files. Native pre-context503/419 cannot guarantee preservation; documented below, not disguised as success.

Independent localPHP8.5 intl+zip:1723tests/616passed/1107environment skips/3978assertions; new presentation15 actually ran. New DB classes total18 cases require strict actual MariaDB. Pint, Node36, Bladecache/clear and diff pass.72syntheticbrowser renders across AR/EN and320/390/768/1440 pass overflow/icon/JS/external checks. Actual headless browser with synthetic network boundaries verifies native noJS multipart, retry after native422, XHR422/503 retention, absolute redirect, real shared expiry cancellation, wrong-account refusal, manual same-account token renewal, same key/files and no automatic resend; not substitute for DB or hosted acceptance. Outside-repo outputs/visa-request-* artifacts contain only synthetic values.

Claude targeted final readonly review ACCEPT/no mustfix, readOnlyViolation=false; no tests rerun by reviewer. All worker paths released. Next exact-source CI/MariaDB, then acceptance and separate staging publication decision. No live hosting/DB/mail/account/legacy/ops writes; no full-visa completion, head/finance/scanner still later.

2026-10-18, base0ff7a26, backend acceptedf5487349. User authorizes employee Vuexy form/private intake, own list/detail and actual request history with Claude larger implementation share and Codex review. D246 original licensed Vuexy Bootstrap HTML10.12.1, existing navy/gold/pearl + IBM Plex Sans Arabic, AR RTL/EN LTR. No new design or business model.

## Scope and non-negotiable boundaries

- Current active VISA employee via EmployeeVisaAccess for EVERY service query and mutation. Own creator and historical department scope, recheck current role/session, no Owner/HR/head creation or horizontal record access. Backend remains sole save authority.
- Approved VisaRequestInput fields including passports array, service route flag/departure/destination; VisaRequestCreation current API and HMAC replay semantics unchanged. Server-generated idempotency key retained on validation and uncertain save outcome; no automatic key replacement that could duplicate a committed request.
- Real paginated active catalog selection without PII in GET URLs or silently capped selectors. All labels/file metadata escaped. No SQL/payload/PII logging on create failure.
- Native multipart works without JavaScript. Progressive XHR reports real transferred bytes only, not fake scanner/progress. Transfer100% means saving, not clean. Validation errors near fields and linked summary; uncertain503 retains inputs/files/key, native failure re-render retains allowed values/key with file reselection notice. Existing generic busy script must not conflict.
- Files stored private pending_scan by existing service. Metadata only, NO previews/download/public URLs/available/ready/manager queue/finance or fake scanner. Host upload limits remain separately unverified.
- Detail uses actual status transitions, never fabricated linear completed stages or raw security audit JSON. Purchased timeline component and existing shell/icons/forms only. Own list server pagination and honest empty state; mobile320/390/768/desktop1440, keyboard, reduced motion, AR/EN.

No hosting/live DB/accounts/mail/legacy writes, no migration/vendor/backend/shared workspace behavior change, no tools/ops access. Exact ownership is registered after read-only plan; no implementation yet. Required independent gates fullPHP intl+zip/Pint/Node/lint/Blade/diff, strict actual MariaDB HTTP/service scopes/CSRF/replay/rollback and synthetic browser states. No full-visa acceptance from these screens.

## Reviewed implementation contract / ownership

Codex integration finding: shared workspace duplicates the linked native error summary, and existing owner-session polling unconditionally navigates away on401/419/zero. Codex owns a minimal generic summary opt-out (one current caller) and a cancelable presentation-only session-expired event, preserving default redirects elsewhere. Once writer releases, form handler keeps draft/key/files, offers login in a separate tab plus EXPLICIT same-account CSRF renewal through existing authorized GET create response (mode=other/stage=form), validates same-origin response/current account and changes ONLY the token. Never auto signs in/refreshes/retries or changes command key; server authorization unchanged. This refines the earlier no-automatic-renewal boundary, not auth policy. Direct native419 remains framework limitation.

Claude plan8ea1e691 read-only completed with no runtime edit. Codex corrections: D094 lists25default and10/25/50/100, never20. Scope creator+current department follows VISA_WORKFLOW_SPEC302; creator/creation department remain immutable (23–24). No role change or transfer rule invented. Auth/department/role rechecked by existing service; rejection as404 for another creator.

Keep catalog selection BEFORE PII/file entry: GET create with mode/selected IDs and a paginated25item picker/search, then explicit final-form step. No POST draft endpoint or repeated file-losing/redrawing selection after PII; no hidden25record cap. Final form carries selected IDs, exposes chosen names and back/change link with clear unsaved-draft notice. Native validation/error503 redraw preserves allowlisted input/key and selected inactive labels without a save or session flash. JS retains DOM/file objects/key after422/503/413/401/419, never silently resubmits or generates a new key. Session/CSRF expiry shows explicit reauthentication guidance, not an unimplemented claim of automatic recovery. No automatic auth/token refresh introduced this slice; native419 is framework behavior with honest limitation, no PII storage workarounds.

Claude owns only app/Visa/EmployeeVisaRequests.php, app/Http/Controllers/VisaRequestController.php, routes/web.php exact new staff.visa-requests routes/import, resources/views/visa/requests/*.blade.php, resources/views/staff/{layout,home}.blade.php scoped links/heading/language URL, lang/{ar,en}/visa_request_ui.php, public/js/visa-request-form.js, public/css/visa-request.css, tests/Feature/{EmployeeVisaRequestsTest,VisaRequestHttpTest,VisaRequestPresentationTest}.php, tests/js/visa-request-form.test.cjs and APPEND own handoff in this card. Codex owns other documentation, workflow registrations, browser fixtures/review and landing. No existing tests modified by Claude. No backend/schema/vendor/shared busy/script edits. Base0ff7a26 before these docs.

Reuse existing submit/icons/shell; stage=form POST-native fallback, XHR using same FormData and real bytes. Unknown POST fields must be rejected except exact protocol keys, not silently discarded. Use plain passports[] repeated controls (or multiline map once) with noJS fallback, no fake dynamic server writes. Store errors except Validation/Auth caught only at save boundary: safe exception-class event,503uncertain never success; do NOT report QueryException bindings. Do not container-mock final creation service; exercise real DB afterCommit fault hook and actual files, as V2-b tests. Context reads for rerender must not create recursive failure when DB is unavailable: retain safe already-authorized shell/selection context and static error view, no bogus successful fallback.

Future size claims clearly distinguish backend10MiB cap from unverified host limits. Metadata-only pending_scan/no URLs, real initialtransition/other persisted transitions timeline. Blade presentation fixtures synthetic only outside real routes; no preview bypass on production route. Gates fullPHP intl+zip/Pint/Node/Blade/lints/diff; actual MariaDB cases registration by Codex, browser AR/EN320/390/768/1440 and native noJS.

## Claude implementation handoff (2026-10-18, uncommitted, for Codex review)

Status: implementation and the registered tests are written, and Codex must-fixes 1–7 are applied. Nothing is staged or committed. All Claude paths are released once this is read; no Claude writer remains active.

Files: `app/Visa/EmployeeVisaRequests.php`, `app/Http/Controllers/VisaRequestController.php`, `routes/web.php` (import plus 4 routes `staff.visa-requests.{index,create,store,show}`), `resources/views/visa/requests/{_header,_names,_pagination,_error,index,create,form,show,forbidden,unavailable}.blade.php`, `resources/views/staff/{layout,home}.blade.php` (employee-only link), `lang/{ar,en}/visa_request_ui.php`, `public/js/visa-request-form.js`, `public/css/visa-request.css`, `tests/Feature/{EmployeeVisaRequestsTest,VisaRequestHttpTest,VisaRequestPresentationTest}.php`, `tests/js/visa-request-form.test.cjs`.

Must-fixes:
1. `errors()` no longer pushes by reference.
2. JS resolves `redirect` with `URL` and follows it only for the same origin and path `/staff/visa/requests/VIS-…`, whether the URL is absolute or relative. The controller returns an absolute `route()`.
3. JS takes the local `#request-error-summary` / `#request-form-alert` by id. The form sets `$hasLinkedErrorSummary = true` (the shell seam is now present). The duplicate status in `_header` is removed.
4. `options()` checks an unknown kind inside the authorized callback.
5. A failed redraw echoes the submitted `request_mode` and IDs exactly. Route and custom-supplier controls stay visible when the submission carried a value or an error for them; `required` is set only while the live route flag is 1. The posted key is echoed as-is and never replaced; an invalid key or a key conflict shows an explicit "new request" link.
6. `form(Request, array $page, int $status)`. `store()` is split into `submission()`.
7. A synchronous XHR `open`/`send`/`FormData` failure releases the form and shows the unknown-outcome message.

Known limitation: when the pre-save shell/selection read itself fails, the native page is a static 503. It does not redraw the draft. It says nothing was saved and tells the user to use browser Back, without promising that values are kept.

Gates (local Windows, no MariaDB):
- php -l on new/touched files: clean.
- Pint `--test`: passed.
- `node --test tests/js/*.test.cjs`: 36/36, including 7 new.
- `view:cache` + `view:clear`: OK.
- `git diff --check`: clean, plus a manual trailing-whitespace scan of the untracked new files.
- Full PHPUnit with intl+zip: 1719 tests, 616 passed, 1103 skipped, 0 failed. The new `VisaRequestPresentationTest` is 15 tests, all run locally.

Not verified: `EmployeeVisaRequestsTest` (4) and `VisaRequestHttpTest` (10) were written but SKIPPED locally because `CRM_MARIADB_TEST` is not set. They have never been executed and need Codex CI/MariaDB registration and a first run; fix-ups there are possible. They cover:
- native and XHR creation, plus same-key replay;
- native 422 with allowlisted input, the same key and no personal data in the session;
- unknown body and file keys;
- a real `afterCommit` fault giving 503, then a same-key replay;
- a rollback with the database down, redrawn from memory;
- CSRF 419;
- refusal of the VISA head before any malformed input;
- 404 for another creator or department;
- logged-out sessions getting a redirect or 401;
- the picker with more than 25 entries, and an inactive choice kept named.

Browser and no-JS evidence at the agreed viewports, and the review itself, remain Codex's.
