# S-02-LIVE1 — Owner staging operation

## Reviewed pending credential reissue — D-236

06 actual owner output: PASSWORD_BYTES=32/PASSWORD_NO_MATCH, not proof of corrupted hash. Old credential exposed in chat, never copied here. Claude prepared07 and Codex independently reviewed its full source against actual schema/hash APIs/locking/proof invalidation. D-236 authorizes only same untouched pendingOWN-0001, no bootstrap reopening or attempts/lock reset or activation bypass. FinalSHA47c0d7fc1207cee4cc110502002d0ad663809e28115f49cd941996d3f2e3f205. Bash-n, fullPHP file-lint, nonTTYrefusal and localLaravelhash selfverify pass. LargePowerShellstdin lint truncation was fixed by public-sourcefile; no sourceerror or false gate accepted. MariaDB rehearsal NOT available and transaction/audit execution remains unverified; operator receipt needed. No live reset/SMTP/session executed. Use /onboarding/login after reissue, not domainroot welcome. Share only nonsecret refusal/result, never screenshot newly displayed password; uncertainCOMMIT/display failure requires inspection before retry.

## Credential mismatch diagnosis

Live06 failed before execution: Could not open input file:/dev/fd/3. No password
comparison or counter increment from this diagnostic. Corrected same06 artifact
uses quoted public-code heredoc into a Bash variable (EOF handled with test-n),
PHP-r argument holds public code only, stdin/dev/tty remains available for stty
and hidden input. No FD3 dependency. Claude accepted launch repair without a
must-fix; Bash-n andPHP-l on source with<?php added tostdin both passed. SHA
33eb796b2860615cd6c1ff5e82b9b942837437e8073b22c56e47f6e7a602bc64.
Await actual safe output; do not retry HTTP/bootstrap or reset counters. Earlier
FD3/hash checkpoints below are historical and superseded.

User configured mail and cleared config cache; identity host was omitted in the
initial operator instructions, then supplied asCRM_STAGING_IDENTITY_HOST. Real
onboarding form now loads. User confirms bootstrap; SELECT screenshot shows
OWN-0001 pending_first_login/must_change1/unexpired temporary password. Latest
SELECT shows failures4/locked_untilNULL, so no current lock. No further HTTP
attempts requested. User supplied a credential screenshot; never persist its
password in artifacts/docs/review prompts. It needs replacement after entry or a
separately reviewed recovery if comparison fails.
06-check-owner-credential.sh is public code only, sourcebf7ec51+staging DBguard,
SELECT/hash comparison without login/reset/counter writes. Secret is entered
through hiddenTTY, no argv/env/history/log; output bytes andMATCH/NO_MATCH only.
Claude closed M1(sourceFD3 andstdinTTY+stty availability guard) andM2(remove one
LF/CRLF, preserve spaces). Bash-n andPHP-l passed; live execution pending.
SHA343cea3cde66ee8aa3b95eeb5863b6bf69ecbc1bc53e3c61a6a823b43b8fe33b.
If aborted and echo remains disabled, operator may use stty sane. No native
server result claimed. Do not retry bootstrap or reset guards/counters.

## Live upgrade receipt, 2026-10-03

Owner screenshot confirms05 succeeded: sourcebf7ec510b7cac089efc0733f36a808ce5a32451d,
bundle0871a9129d64a4e22daa6b72d338464ab85dc946c0b2265dabae234d5afdcdf2,
8231484bytes, releasebf7ec510b7ca-fbddf1d241164286bd499add0c4ee2c6,
previous_releasef5081cca40fd-14878b3093a6c842b2c07f8deec0c1d0,
environment_checks passed, document_root/home/caesar/caesar-crm-staging/current/public.
Independent live GET / and/up return200, titleCaesar CRM. These prove release
publication and HTTP health, not configured SMTP or an activated Owner session.
Next private mail/identity configuration and trusted bootstrap; no repeat05,
upload or DB1 migrations. Full Owner login and rollback remain unverified.

## UPGRADE-MODE incident and review

Final41a4edfecdb4a9e5c277b4123564c3795e3fd97c accepted by Claude without blockers;
all eight checks succeeded. Linux quality458passed/399MariaDBskipped/4037assertions;
native positive0750/nobody and seven denial cases ran. Local full857/368passed/
489skipped/1781assertions. PR34 mergedb6119a73191b5fd34ba92cc0c7f13dc591dd1e42.
Corrected paste05-upgrade-bf7ec510.sh replaces04, not a second application upload:
52432bytes; Bash-n passed; command_sha256
28fa92eea726e0a788339f8f5d1acef54b230ecb453ccb50c89279a844905d30,
tool_sha256cefe753d208081c5471e18443f953dc7a4e186fd6aa8f99c1d679da1df91cf87.
Manifest/app identities unchanged. Do not rerun04. Wait for05 receipt and live
current/HTTP evidence; SMTP/identity configuration and account remain next steps.
Claude L1 stale04 references superseded here and at state/task/verification tops;
O1 missing fixture group diagnostic is optional and CI provides actual group.
The pending sentences below record pre-review state, not current acceptance.

Owner screenshot 2026-10-03: uid2062; current still targets
releases/f5081cca40fd-14878b3093a6c842b2c07f8deec0c1d0, releases0711,
published release0750 caesar:nobody. The 04 paste stops at publishedReceipt's
exact0711 guard before activation lock/consume. Do not retry04 or change live
permissions. PR33 merged6ce1dec; appbf7ec51 upload is still the same target.
Claude read-only plan accepted a narrow publishedDirectory check:0711 or
0750/nobody only, retaining common owner/canonical/no-links/no-writes guards.
No first-install/new-layout/env/DB/mail/SSH changes. Tests use a real cPanel
group fixture via argv-only sudo chgrp on one validated owned temp release,
plus refusal of wrong-group750,755,751,700,710,group-write and linked releases.
CI provisions missing nobody group on disposable runner only. Paths/acceptance
are registered as S-02-LIVE1-UPGRADE-MODE in TASK_BOARD; base6ce1dec,
branchfeature/s02-staging-release-mode. Local focused78/15passed/63Linuxskipped/
59assertions, Pint/diff passed. Linux results and immutable Claude review pending.
No corrected paste may be handed off until those gates pass.

## UPGRADE implementation checkpoint

Accepted final tool source736ea2af245835563624baea9f66d190788c978a: Claude targeted
re-review found no must-fix, all eight push/PR checks successful, Linux quality
450 passed/399 skipped/3643 assertions with no lstat warning. Local full suite
849/368passed/481skipped/1781assertions. Generated trusted paste targets the
already uploaded applicationbf7ec51 (not tool commit); Bash syntax passed.
Artifact04-upgrade-bf7ec510.sh (52000bytes), command_sha256
318f5a363adb12cb35cf333af9c74dd50756649255b93c3bafb271950e303a25,
tool_sha2562668f56099372878a5152f082514c7aa4912a1850a42243ec9667bcd27978282,
manifest_sha25620b7da04fd3f3f7c19ede28afdd2f025dfc04b3d28e5e2d587775c0b7ec3c38c.
Only the owner runs this through trusted cPanel. No live switch claimed until
receipt/current/HTTPS evidence; never paste first-install or rerun DB1. Mail/
identity settings remain unchanged by upgrade; private configuration comes next.

Claude accepted75754d2 with CI condition, no must-fix; optional O1 clarified:
never blindly rerun upgrade after failed publication, inspect exact residue.
Linux CI exposed one warning for the missing-env refusal scenario despite green
job status: avoid lstat on a known missing env before existing regular-file check.
This is fixed without suppressing/changing the test. New head needs CI and
targeted review. Local full849/368passed/481skipped/1781assertions; MariaDB
472/6963 before and after full recreation in push/PR. No live activation yet.

Base02219fab9f6b19c45ba867b9e883f87d7c63300d; Codex branchfeature/s02-staging-upgrade.
Registered deployment paths only. Shared activation pipeline retains first-install
guards; upgrade validates current/receipts/runtime links/Composer/handler, rejects
same source/residue, requires existing private env, preserves old releases and
atomically replaces current via .current-next. No DB/account/mail/unlock mutation.
Local focused70tests/15passed/55Linuxskipped/59assertions; Linux CI still required.
Claude immutable review required before generating the live upgrade paste.
Already uploaded artifactbf7ec51 remains the application target: do not re-upload.
Code-only rollback operator command remains a separate pinned review; preserving
the previous release is not proof of a successful live rollback.

## Private upload checkpoint, 2026-10-03

PR32 merged after all eight final-head checks passed, merge02219fab9f6b19c45ba867b9e883f87d7c63300d.
Uploaded exact reviewed source bf7ec510b7cac089efc0733f36a808ce5a32451d,
GitHub artifact11270618840 from push run37114494179. Downloaded artifact digest
a6eab509f2875403027e8f0d3bbd5e86601e7363c5fdfc58b02d27a6e815c718 verified;
manifest/source and bundle bytes/hash verified; private scratch roundtrip passed.
Bundle8231484 bytes, SHA2560871a9129d64a4e22daa6b72d338464ab85dc946c0b2265dabae234d5afdcdf2.
Pinned SSH probe protocol2/upload-only/PHP8.4.26/no missing extensions succeeded.
Binary stdin upload returned received-not-activated with the same bundle SHA.
The server inbox is now occupied: do not upload again or overwrite/delete it.
No current link, shared.env, SMTP, schema or account changed by this transfer.
Next: reviewed upgrade implementation and trusted cPanel activation, preserving
the existing release and configuration; never rerun first-install or remove
current to bypass its guard. Local verified artifacts:
C:/Users/DELL/Documents/Codex/2026-09-09/new-chat/artifacts/owner-live1/ready-bf7ec510/.

## READY implementation slice

Final code review: Claude accepted fixed d57bec9762ab580aac0ebc0062269a2cf13e6e59
without must-fix. All eight push/PR checks passed. MariaDB jobs111177666308 and
111177770071 each ran472 tests/6963 assertions before and after full recreation,
without skips; Linux PTY test included in fail-on-skipped filter. Optional O1:
explicit final cancellation branch not exercised by PTY (interruption at first
prompt is covered); O2 existing generic safe email error remains for now; O3
historical docs retain old readiness/count statements, superseded by this
current checkpoint. DB1 evidence file change belongs to the prior registered
DB1 documentation card, not additional READY runtime scope. No deployment or
account creation: reviewed upgrade remains next.

Base: main 14c9f5a38539a76991d55f22bb10d0dab3f1ce30. Review the fixed
HEAD supplied to Claude, including only the registered READY paths. Local full
suite: 839 tests, 367 passed, 472 skipped, 1766 assertions; focused commands:
45 tests, 5 passed, 40 skipped, 18 assertions. Pint passed. Skips are not live
MariaDB/PTY proof: Linux and real MariaDB CI remain required. No release uploaded
or account created. User screenshot confirms DB1 completed: 13 tables and
HEALTH_HTTP 200; do not rerun the empty-database-only migration script.

Codex removes only the two temporary hard locks; all existing authentication,
transport, TTY/confirmation/bootstrap guards remain. Registered tests include
FirstOwnerEmailDeliveryTest to exercise the actual command with a real MariaDB
queued challenge: log refused without changed work/network and valid SMTP
boundary transport delivers a token accepted by the existing receiver. Invalid
command limits refuse before DB/mail, and real PTY reaches DB confirmation
without creating an account. No live unlock or SMTP/account creation in this
slice. Fixed-commit Claude/CI required before release.

Explicit user request: run the real Owner on staging, then the user creates
their account. Not a public demo or bypass of email/TOTP/session controls.
Codex implements; Claude plans and reviews. Planning only at this checkpoint.
Allowed planning paths: this card, PROJECT_STATE, TASK_BOARD, VERIFICATION.

Current UI3 PR31 head 5bcc24c has eight successful checks and accepted Claude
code/docs reviews; merge is authorized as part of the requested publication.
Installed ACT1 source f5081cc; domain current/public, private shared .env.
Last user-supplied db:show: dedicated MariaDB caesar_crm_staging, runtime
caesar_crm_stg, 0 tables. This is historical evidence, not a current remote read.
DB1 acceptance is conditional on runtime/migration user separation; implement
the approved separation rather than silently deferring it. Credentials remain
in the user's trusted cPanel terminal, never in chat/Git/logs.

Outstanding concrete operations:
1. Confirm separate migration user and restrict runtime privileges; backup
   dedicated schema privately, execute reviewed migrations, verify status.
2. Deploy reviewed UI/runtime code to a new release and preserve current for
   rollback. TrustedActivation is first-install-only and must not be rerun or
   have current removed to bypass its guard. No wider SSH key capability.
3. Review removal of hardcoded command readiness locks only after implemented
   activation/login gates and receiver checks are proven. No env unlock bypass.
4. User enters SMTP credentials privately; HTTPS/session settings verified.
5. Trusted interactive bootstrap, email worker, user completes real password,
   verification, TOTP/recovery confirmation, normal login and Owner pages.

User confirmed caesar_crm_migrate linked to caesar_crm_staging with ALL
PRIVILEGES; actual grants still need live inspection. SMTP supplied:
mail.caesar-road.com:465, authenticated implicit TLS, sender/login
it-department@caesar-road.com. No password supplied or requested.
PR31 merged to main14c9f5a; its four main checks passed. Pinned SSH probe now
returns protocol2/upload-only/ready/PHP8.4.26/no missing extensions. No server
files, schema, SMTP configuration or account changed by this planning card.
Acceptance: actual HTTPS Owner session and workspace navigation, no preview,
email/TOTP required, signed-out denial, database migration evidence, rollback
boundary kept separate from schema. No claim that section business features
are implemented.

## Claude planning handoff, 2026-10-03

DB1 can use installed f5081cc: migrations unchanged. Runtime requires only
SELECT/INSERT/UPDATE/DELETE, separate migration user supplies schema privilege.
Verify actual tools/config-cache/grants/empty dedicated database before backup
and migrations. Do not use SHOW GRANTS in screenshots: MariaDB may expose
authentication hashes. Diagnostic query returns privilege names only.

Next bounded code paths accepted in plan (not implemented):
- Upgrade: TrustedActivation.php, build-trusted-bootstrap.php, deploy README,
  TrustedActivationTest.php, TrustedActivationBootstrapTest.php. Shared checked
  release construction, distinct first-install/upgrade checks, current receipt
  and handler validation, reject residue/same commit, preserve old release,
  atomic next-link switch and separate code-only rollback. Existing shared.env
  remains private/unreplaced. Upgrade profile may accept smtp and identity-on,
  retaining HTTPS/session/security invariants; first-install profile unchanged.
- Readiness: BootstrapFirstOwner.php, DeliverFirstOwnerEmail.php, stale delivery
  comment and existing command tests. Remove hard locks only after reviewed
  activation/login evidence, retain trusted TTY, one-time bootstrap, exact DB
  confirmation, SMTP/origin fail-closed behavior and mandatory email/TOTP.
No runtime policy was changed by the plan. Each code slice needs fixed-commit
Claude review and CI before upload/operation.

Codex correction to planning claims: local empty bootstrap/cache does not prove
live config-cache absence; inspect it before migration overrides. Do not send
arbitrary rollback command, run first-install again or delete current. SMTP
credentials remain user-only; mail configuration and secret entry are pending.

DB1 read-only diagnostic reviewed by Claude: passwords prompted, no SHOW GRANTS
or hashes; M1 schema-grant escaping corrected via CHAR(92) normalization and
grant schema name shown. Global runtime grants are shown too. Bash syntax
validated locally; no live diagnostic execution yet. User must restrict runtime
to SELECT/INSERT/UPDATE/DELETE in cPanel and share non-secret diagnostic output
before backup/migrations. External command artifact:
C:/Users/DELL/Documents/Codex/2026-09-09/new-chat/artifacts/owner-live1/01-database-check.sh.
Claude's targeted re-review closed M1 with no remaining must-fix. Empty grant
output is inconclusive, not proof of no privileges; inspect safely before any
migration. Never share unredacted SHOW GRANTS/authentication hashes.
