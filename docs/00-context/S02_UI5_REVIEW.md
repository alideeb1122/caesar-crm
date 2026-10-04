# S-02-UI5 — Owner form feedback and visual consistency

2026-10-04 UI5 final: Claude immutable ace2efc..2b78606 ACCEPT/no must-fix; all eight checks green. Strict MariaDB500 tests/7590 assertions before and after recreation (run37192505667/job111407490553); Node5/5. PR36 merged main a378d8b. Runtime source2b786066f67e670e1e0dd332dfae819193fbdd45; bundle SHA2566a31519612d70478cae155745e4c05df6cf4282d7f213be3dcc5442665e5d89f; release2b786066f67e-2a11dafdb218d5aa2d7b50676213c365, environment_checks passed, previous ea4230e retained. Live initially served old PHP despite correct symlink/document root; view:clear alone insufficient. Owner explicitly approved account-level LiteSpeed detached-PHP restart through vendor .lsphp_restart.txt mechanism; no configuration/credential/security change. Browser then confirmed new hashed JS, busy forms, Tahoma and padded headings. Live AR/EN duplicate TEST_DEPT_01 stays on localized form with summary/inline error and retained input; existing inactive department preserved. Inactive-department employee rejected on accounts with retained fields and zero accounts created. Seventeen visible desktop nav/language icons measured21.6px; collapsed/expanded rail stable. Public root302/login200/up200/preview404/.env403. Viewport override attempted390px but actual browser remained1536px: mobile live acceptance NOT claimed; override reset. Screenshot ui5-live-department-error.jpg outside Git; browser left on clean Arabic departments. Supersedes pending UI5 checkpoints below. ORG1c/d staff login/activation remains separate.

## 1. Identity and boundaries

Owner explicitly requested correction and immediate staging publication on 2026-10-04 after previously recording notes only. Codex implements/tests/documents, Claude plans and reviews read-only. Existing staff authentication and department activation remain separate ORG1c/d work. No schema, credential, SMTP, or role policy change.

## 2. Sources

- D-037: clear loading, success and actionable safe errors, retained inputs.
- D-237: icons, hover/focus rail, welcome and restrained Owner shell.
- D-238: protected organization setup; inactive department creation, one-time staff credential handoff.
- PRODUCT.md: professional bilingual daily-use UI, reduced motion and no silent failures.
- Owner feedback recorded outside Git in design-feedback-2026-10-04.md; implementation authorization followed the notes-only request.

## 3. Fixed point

Branch feature/s02-owner-forms-feedback; base e13782a (runtime ea4230e). First review commit ace2efc.

## 4. Planned changes

Session polling GET lacks X-Requested-With; StartSession records it as previous URL. With no-referrer, Laravel validation falls back to /owner/session-status. Add AJAX header and explicit localized form error destinations with whitelisted input; preserve no-referrer and no-store, credential handoff direct POST, and authentication checks. No generic catch of server errors.

Panel headers currently lack panel-heading, forms are grid children with default paragraph margins, rail width/padding can clip inline SVG. Fix shared layout/spacing, stable SVG dimensions, meaningful section/action icons, shared native-submit busy component/controller with bilingual messages. Do not intercept POST with fetch or store form credentials.

## 5. Acceptance and verification plan

- Real MariaDB regression: session-status between page GET and duplicate/invalid POST, no Referer; correct AR/EN redirect/input/errors, unchanged row/audit count and no secret input flashed.
- Presentation regression: icons, headers, field errors, content-hashed changed assets, loading semantics.
- JS tests: polling AJAX header, native submission, duplicate prevention, invalid forms and pageshow reset.
- PHP full suite/Pint; strict MariaDB CI before/after reset, full Linux deployment suite.
- Live staging duplicate TEST_DEPT_01 and invalid account validation only; no extra live accounts/rows, AR/EN plus desktop/mobile.

## 6. Risks and deferred work

Busy state is client double-click protection, not a new server idempotency contract. Existing department uniqueness and atomic audit remain. Staff credential lost-response recovery remains separate ORG1 work. Design standards apply to future roles through reusable components, not a claim that those roles are implemented.

## 7. Claude request

Read only. Review bounded plan first, then immutable delta against this card. Report blockers/important/optional issues; do not edit files or run live operations.

## 8. Review result

Claude reviewed e13782a..ace2efc: application implementation accepted, B1 test expected the wrong error (prohibited password precedes inactive-department policy). Corrected before publication by separate tampered/password and ordinary department_id scenarios in both languages. First real MariaDB CI caught the same test defect; no runtime deployment occurred. O3 addressed with explicit aria-label for collapsed links. O1 blind timed retry after interrupted POST not adopted: a lost credential response must not imply safe automatic re-creation; pageshow/cancel reset is tested. Final code/CI review pending.

Local verification: 909 PHP tests, 394 passed / 515 environment-dependent skips, 2105 assertions, zero failures/errors. Five Node unit tests pass (native submit/duplicate/invalid/cancel/pageshow/AJAX wiring). Pint, git diff --check, JS syntax and Blade compile pass. Existing workspace tests now assert actual heading text rather than exact decoration-free HTML. Real MariaDB tests remain pending CI; local skips are not runtime acceptance.

First MariaDB run37192287672 failed six new test scenarios only: two wrong account error expectations (B1) and four revocation fixtures omitted required revocation_reason. Correct fixture to the actual revocation CHECK pair, not weaken schema or production behavior. Re-review and rerun pending.

Claude plan ACCEPT with required typed reauthentication exception and no postcommit handoff reads; adopted before edits. Extend scope to OwnerSessions::reject() and OwnerReauthenticationRequired.php only; subclass preserves existing ValidationException handling. Browser measured current headers padding 0px; icons have dimensions, but collapsed rail available width/gap can clip them. No claim of broken font asset: current stack exists, typography refinement is visual. No DESIGN.md exists; PRODUCT.md and current approved UI rules guide this focused correction.
