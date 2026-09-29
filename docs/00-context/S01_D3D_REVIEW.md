# S-01-D3d — fixed upload gate

Status: independent code review accepted, local full suite passed; Linux CI pending. Not installed or deployed.
Owner: Codex. Reviewer: Claude, read-only. Base: a22ef86.

## Scope

UploadInbox.php serializes the private fixed inbox with a persistent nonblocking flock. Under the lock, an interrupted regular partial owned by the account with mode0600 and a single hard link is removed; a present bundle.zip is never overwritten. BundleReceiver still checks SHA256 and its transport limits. The digest proves received bytes, not source approval. No ZIP opening, extraction, application activation or database access is in this command. The later consumer must rehash against its current request before opening the archive.

upload-gate.php accepts only crm-staging-probe and crm-staging-upload followed by one lowercase64-character SHA256. Destination is /home/caesar/.caesar-crm-deploy/inbox, not caller-supplied. Shell, SFTP, arbitrary paths and extra command text are denied. Linux/PHP8.4+ and the non-root caesar home owner are required for uploads. The shared account UID remains a trusted boundary, not an OS sandbox.

GateUpgrade.php is for the authenticated owner terminal only. It requires the exact expected old gate SHA256, retains a private backup, writes the replacement through a new0600 file and atomic rename, and leaves authorized_keys untouched. A matching new gate is repeatable. File data is fsync'ed; no parent-directory durability guarantee is made.

build-upload-bootstrap.php composes a self-contained public-source installer for the existing /usr/local/bin/ea-php84 forced-command path. It contains no SSH key or database secret. It must be generated from reviewed source and installed only after action-time owner confirmation to expand probe-only access into upload-only access. Private keys remain local; no GitHub SSH secret.

## Verification

Targeted Windows PHP8.5.6:28cases,15passed,13Linuxskips,45assertions, no warnings. Full local suite:122cases,99passed,23platformskips,348assertions; Pint and diff-check passed. Linux CI is required for crash termination, ownership, links and permissions; local skips are not acceptance evidence.

Claude initial and targeted closure session0a32706b-9244-40da-99d2-137fac986487 completed read-only with readOnlyViolation=false in both. [Raw reports](S01_D3D_REVIEW_RAW.md). F1 long pasted base64 line and delimiter guard fixed; F2 ordering regression fixture and error assertion fixed. Codex also corrected new-lock chmod ordering under ambient umask and stdin-script stderr handling, tested with a real piped installer refusal. Targeted closure found no blockers; no more source review required unless Linux fails or code changes.

Optional review notes remain explicit: crash test kills a controlled lock-owning child, not the actual receiver; protected gate-new files can remain after a process crash; receive-bundle.php is a standalone test harness and must never bypass upload.lock by targeting the fixed live inbox. Interrupted publish after link may safely leave an occupied inbox requiring inspection, not automatic overwrite.

No server files, public handler, .well-known, database or Production changed. S-01 is still open for live transport, private runtime, activation, HTTP verification and rollback. PR4 remains draft above PR3; no merge.
