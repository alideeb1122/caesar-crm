# S-02-ORG1c — Staff first login and activation

Owner requests begin on 2026-10-04, Claude planning/review and bounded implementation assistance permitted. Base f2c4c81; branch feature/s02-staff-first-login. Existing ORG1a/b and UI5 are live; staff login/activation not implemented.

Sources: D-035/036 permanent codes and temporary handoff; D-038 sessions; D-084/088 scope and role grants; D-171 verified recovery email; D-180 fixed policies; D-190 inactive departments; D-238 Owner-only TOTP. S02_ORG1_REVIEW.md records earlier split and unresolved recovery-code schema coupling.

Plan first. Define small reviewable first slice(s), exact paths and reused password/email/session boundaries with tests. No changes to Owner authentication semantics, broad architecture, schema or real accounts. Do not fabricate mobile/business acceptance. Staff recovery representation may need an explicit decision; do not invent TOTP enrollment for staff to satisfy schema.

Initial candidate: credential verification and restricted first-password session, then verified email/activation and normal staff session, then Owner department activation. Reuse existing UI icons/loading/error style where HTTP screens are introduced. Final ordering awaits bounded Claude plan and Codex review. Separate first-login capability from HR/head create-account permissions (ORG1d) and operational modules.

## ORG1c-1 implementation contract

Claude plan session 29b60094-bff8-4294-a00b-f894dd78453d accepted the restricted credential/password slice. Codex adjustment: extract the two existing concrete credential/password engines into PasswordCredentials and FirstPasswordChange rather than make staff depend on Owner-named services. Owner predicates and behavior remain unchanged. No generic framework or role flags.

Claude bounded implementation ownership: app/Identity/{PasswordCredentials,FirstPasswordChange,FirstOwnerCredentials,FirstOwnerPassword}.php only; mechanical engine extraction, no predicate/policy changes. Codex owns StaffFirstLogin.php, its controller, routes/web.php, EnsureIdentityHttp.php, bootstrap/app.php, staff-first-login views/languages/CSS, focused tests and CI contract filters. No schema, deployment, real accounts or normal authenticated staff sessions. New routes use staff/first-login and the staff-first-login.* names. Own layout and HTTP guard must not reuse Owner logout/identity routes.

Acceptance: pending employee in active department, or head/HR in their eligible department, can obtain a 15-minute server-side restricted proof and replace a temporary password once. Verify counters/lockout, expiry, password policy, CAS, security mutation and isolation against Owner sessions. No TOTP, recovery codes, activation or department access in this slice. Email verification and normal staff session are explicitly later work. Recovery email/admin reset interpretation awaits Owner reply before later activation slice.

## Review and verification checkpoint

Claude extraction b04d49fd-d750-4f35-a3f5-8ec9ec1940d4 completed its four paths; Codex reviewed full diff and added same-connection guards to shared engines. Owner predicates remain unchanged. Staff CAS pins mutable security fields, including role/department/email, as well as revalidating proof after the external password check.

Independent review 33b08f99-b22d-4aed-a35c-61158d570131 found no staff-service or Owner-regression blocker, but P1 invalid schema fixtures and P2 empty-store isolation test. Codex fixed terminated fixture (cleared credentials), removed impossible null role, passed actual staff proof into Owner guard, and restarted before OwnerSessions check. Optional gaps closed: valid at 899/rejected at900, Owner failure counter unchanged, explicit expiry/department/email network races. Http fake factory replaced before scenario fakes so inherited success stub cannot mask fail-closed tests. Known existing semantics: an invalid restricted-setup GET invalidates the current browser session; not changed in this slice. Targeted re-review and strict MariaDB required.

Local pre-correction full suite945 total/401 passed/544 environment skips/2172 assertions; Node5/5, Pint pass. Anonymous AR/EN form inspected in actual browser at port8016: icons and correct language link confirmed; no test credential entered. No live acceptance or mobile claim. CI contract adds StaffFirstLogin to both strict before/after-recreation filters.

Runtime checkpoint 9b64071: strict MariaDB535 tests/8268 assertions had one failure in existing Owner concurrent-counter subprocess test. The embedded PHP string manually constructed FirstOwnerCredentials without its newly injected engine; workers exited before FOR UPDATE. Expanded Codex scope to that test's construction line only: resolve the actual service through Laravel container, preserving worker processes, real row locks and all assertions. Not a lockout-policy defect; do not bypass or weaken concurrency test. Follow-up CI and targeted Claude review required.

## ORG1c-1 final code acceptance

Accepted candidate92432e983db3ca2001015e69ce3ba1ef0ec36bb4, draft PR37. Merged current main ancestry into feature without runtime tree changes (16a86a2 and92432e9 both tree853b9a7c394cc7741c78063ebcce8b1d2316f861); documentation-only conflict markers removed while preserving final UI5 notes and all main content. This prevents prior already-merged UI changes appearing again in PR.

Claude33b08f99 targeted re-review ACCEPT and one-line Owner worker follow-up ACCEPT, no must-fix. Strict MariaDB run37194962901/job111414809958:535 tests/8273 assertions before/after recreation; final head push and PR checks all eight green, final PR MariaDB37195109832/job111415245075. Local946 total/401 passed/545 environment skips/2172 assertions; Node5/5/Pint/diff pass. Anonymous AR/EN browser proof saved outside Git as org1c-staff-form.jpg. Real staff/Owner separation, password policy/lockout, expiry899/900, security races, restricted session files and HTTP flow were exercised on isolated MariaDB; no fake business data or live mobile acceptance.

Status: first restricted password slice accepted, not full ORG1c. PR remains draft; not merged or published, no live staff created. Next: email verification/outbox, normal staff session/activation, Owner department activation in separate slices; recovery-policy reply pending. Future actual staff creation remains prohibited until complete first login/recovery capability. Final docs checkpoint local-only commit after tested runtime head; no application changes in it.
