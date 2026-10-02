# S-01-D4-ACT1 — trusted first install, not SSH activation

Status: code da4f81b accepted by Claude and all8 checks green; final docs/merge pending.
Codex implements/tests; Claude independently approves plan and immutable code.
Base main838a2b4af04941c9a2ddbc6557b296a08a19aa91, branch
feature/s01-trusted-activation. AUTH8b-3 and D4-LANG are merged and accepted.

User approved trusted cPanel terminal availability and staging-only document
root current/public, old public preserved, SSL/rollback required. This replaces
the historical fixed-docroot assumption only after live checks. SSH stays
protocol2 upload-only, no shell/SFTP/activation or key expansion.

Scope proposed: one trusted-terminal-only first-install tool reusing
ConsumedInbox/ReceivedBundlePreflight, retaining private candidate/archive
pairs, and copying a reviewed release to a new release directory. Strict SHA,
identifier, owner/mode/symlink/hardlink/existing-content guards; locked/atomic
switch; fixed canonical account paths; no arbitrary commands. Refuse a forced
SSH invocation/root/wrong account/runtime. Never migrate, contact DB/SMTP,
create Owner or open identity/bootstrap/email flags. First app welcome/health
only; real Owner trial follows a separate DB/readiness card, not fake login.

Accepted code paths: tools/deploy/TrustedActivation.php,
build-trusted-bootstrap.php; tests/Feature/
TrustedActivationTest.php and TrustedActivationBootstrapTest.php; this card,
S01_D4_REVIEW, PROJECT_STATE, TASK_BOARD, DECISIONS, CHANGELOG, VERIFICATION,
tools/deploy/README.md. Existing consume/extractor/gate remain unchanged.

Must correct initial plan before code:
- A0755 public tree behind0700 releases/root cannot be served by nobody. Every
  static ancestor needs traversal; private app/env/storage remain inaccessible.
  Do not solve by recursively exposing private code/runtime. Web PHP must run
  as caesar; actual HTTPS/phpversion/user requires live evidence before switch.
- ACME link cannot target shared/.well-known behind0700 shared. Use a separately
  public-readable fixed ACME tree with safe existing-data preservation. Check
  LiteSpeed link support and challenge serving; certificate validity alone is
  not renewal proof. Parent handler inheritance is unverified, not guaranteed.
- Candidate promotion copies, never breaks the candidate/received pair.
- No File Manager upload: reviewed generator embeds trusted installer/source
  into the cPanel paste; actual app bundle uploads automatically via protocol2.
- Source SHA/CI manifest and bundle hash chain must remain identifiable after
  promotion; no unexplained ID called latest-main. Never publish oldS01 bundle.
- No existing shared.env overwrite, no secrets in command/error/JSON/log. Exact
  staging identity-off/file session+cache/log mail config and nonempty valid
  encryption key required; store credentials privately by user, not in chat.
- First rollback preserves original public/docroot, no DB schema rollback. Do
  not claim multi-release OPcache/realpath behaviour verified by first install.

Live F0 read-only UID/mode/handler/old-inbox hash/env-existence requested from
user. No new bundle uploaded or inbox consumed until that evidence and reviewed
tool. Pinned SSH probe succeeded protocol2 PHP8.4.26, extensions present.

Acceptance to refine: Linux tests for guards, exact handler preservation,
public ancestor traversal/private isolation, valid/rejected.env without leaks,
candidate-pair retention, provenance/digest mismatch, incomplete/unknown target
refusal, switch failure leaves old link, rollback; generated script public
source-only/no secrets/fixed commands; CI+built artifact+Claude exacthead review.

Live F0 user screenshot2026-10-03: CLIuid2062(caesar), gid2066(caesar),
only group2066; appRoot and oldpublic caesar:nobody0750 (not historical0755),
oldinbox bundle caesar:caesar0600 nlink1. SHA confirmed
b7f3d399beaba1cc69404814ad8815f772e01cb1556c6ae84b915a34d148567d.
Oldpublic handler is the standard cPanel BEGIN/END block with
AddHandler application/x-httpd-ea-php84 .php .php8 .phtml.
shared/.env absent. Preserve appRoot mode/group; new ancestors must allow
static traversal without exposing private files. CLIuid does not prove webPHP
uid, symlink/AutoSSL behaviour or DB state. No need repeat these F0 commands.

Claude refined to a single install(manifestJson, expectedCommit) and an embedded
build-trusted-bootstrap entry, no installed CLI file. Review still has four
must-correct assumptions before code: root0750 caesar:nobody already permits
web-group traversal (do not require o+x/change root); cannot hold upload.lock
while ConsumedInbox acquires it independently; known old inbox needs reviewed
park-only paste before automatic new upload; compare copied zip-tree identity
before adding/changing runtime links/.htaccess/receipt. No blind acceptance.

Verified main artifact11251724600/run37066102039 source838a2b4 downloaded to
local artifacts/release-838a2b4. API artifactdigest7a36b0e39f6366157e02c2e098d8f99dea456dc1d7147b9bdbe41812d5e037d4
matched; manifest bundlehashbc240a9aa2578af3213ab8825f250755126505f17a1a1bebf709cda7127c18c4
and8227567bytes matched. ReleaseBundle re-extracted safely, bothAR/EN login.php
present. All4 mainchecks green. Nothing uploaded/extracted on the server.

Final accepted corrections: park-old generator hardcodes historical SHA and
only preserves old candidate/archive pair. install embeds approved manifest+
expected commit, refuses old SHA, takes separateactivation.lock before consume
(which alone owns upload.lock); groupnobody traversal accepted unchanged.
Verified copy compares zip identity before runtime additions and again after
an exact allowlist of env/storage/cache/ACME links, handler and private receipt.
Existing current/nonempty releases/residue refuse, first publication only;
rollback is cPanel returning to preserved oldpublic, no DB rollback claimed.
Generator entry pins account/paths, rejects root/forcedSSH, no installed CLI.
If shared.env is absent, accepted fixed identity-off staging/file-cache/file-
sessions/log-mail/sync template generates APP_KEY server-side once at0600;
never overwrites an existing env or prints its values. No DB credentials.
This supersedes the earlier env-never-created proposal; fixed public defaults
and random key avoid manual file upload/config before first welcome/health.
Use existing ReleaseBundle extraction as verified byte-copy from received zip
to the new incomplete release, retaining candidate pair and comparing cached
candidate too; no new custom archive validation or trusting mutable cacheddata.

Implemented candidate: TrustedActivation and generator with two modes plus54
tests (14 passed locally/40 Linux skipped/44 assertions). Pint/diff/PHP syntax
and both generated PHP bodies compile locally. Linux ownership/locking/ACME/
pair/runtime checks are not yet proof; CI and Claude exacthead review required.
Known old bundle is not available locally now. Historical verification records
artifact11025135192/sourcea28207f and exactoldSHA/8098610; git diff of its
ReleaseBundle to current is only added lang allowlist (no stricter rules),
but actual old-zip re-extraction is still a live check. Failure retains residue
and must be inspected, not force-deleted. No generated command used live.

Code ec0405800da55d32b2d321be18ff8486edac0cf9: all8 push/PR checks green.
Linux PHP8.4 gate327 passed/369 database skips/2355 assertions, including all40
Linux activation scenarios (no platform skips). MariaDB push37069902635 and
PR37069966987 succeed; push logs show442 tests/6333 assertions before/after
full reset, no skips. Read-only Claude implementation review is pending.
Refactor fccfa2b separates web traversal from directory safety and runtime
inventory from comparison; current code needs exact-head review/new CI. Full
local696/260 passed/436 platform+database skips/1112 assertions, Pint/diff pass.
Historical artifact11025135192 API now404; not downloaded or reverified.

Claude ec04058 review found M1 late ACME/Composer checks and M2 undocumented
retry recovery. Corrected: read-only ACME validation (missing old tree is empty)
and archive layout/Composer check precede consume/extraction/env creation;
handler capture moved inside activation lock. Tests now require intact inbox
and no releases/shared residue for these failures, plus missing-tree success.
README documents separately reviewed exact-path private quarantine of one
identified unpublished release, only with current absent and old docroot still
unchanged; retain all candidate/archive/shared-key/ACME data, no blind deletion.
Welcome `/` is the first HTTP gate; `/up`503 is expected without DB until DB1.
Artifact API digest/source/bundle proof remains an explicit operator gate.
Targeted Claude re-review/new Linux CI pending; no live pastes permitted yet.

Final review: Claude accepted b6ce2db M1/M2; e967256 optional challenge-marker
change exposed a real interruption case because source itself may contain that
directory. Fixed da4f81b builds new ACME in fixed .acme-incomplete sibling and
renames it only after copy completes; any sibling residue refuses early. Source
fixture now includes nested challenge token, happy copy preserves bytes; partial
sibling including challenge refuses before consume/env/release. Cached candidate
comparison now precedes release extraction. Claude accepted da4f81b with no
must-fix. Low follow-ups: file/link forms of sibling refusal, mid-copy failure
test, directory fsync durability, source size/copy-comparison concurrency under
accepted shared-UID risk; not claimed verified, no new framework required.

All8 da4f81b push/PR checks green. Linux333 passed/369DB skips/2547assertions;
all46 Linux activation scenarios executed. MariaDB push37071188074 and
PR37071192865 each442/6333 before/after full reset, no skips. Localfull702/260
passed/442Linux+DBskips/1112assertions; focused60/14passed/46Linuxskips/44.
Pint/diff pass, existing gate/extractor/consume/preflight byte-unchanged from
base838a2b4 by actual git diff. Final docs-only head CI required before merge.
Next live action is reviewed park-old paste, no new bundle uploaded yet. After
that latest green main artifact must be reverified and uploaded automatically.
