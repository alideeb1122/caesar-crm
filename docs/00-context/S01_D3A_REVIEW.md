# S-01-D3a — private artifact extraction, not deployment

Owner Codex; reviewer Claude read-only. D-223 approves shared staging UID with its stated risks, not permission to touch old apps or to copy the private key to GitHub.

## Scope and fixed reference

- Branch feature/s01-staging-release; base a107a224b930096d4dba4269056ac341d83f89ef.
- New uncommitted files tools/deploy/ReleaseBundle.php, tools/deploy/check-bundle.php, tests/Feature/ReleaseBundleTest.php. Read complete new files, not just git diff.
- CI change: zip extension explicitly requested. No deploy job/secret added.
- S-01 acceptance criteria and S01_D3_PLAN_REVIEW.md are references. This slice implements only inspection/extraction in private scratch; no server gate change, receiver, switch, rollback, builder, DB or migration.

## Contract

ReleaseBundle::extract(BUNDLE, NEW_SCRATCH) accepts runtime-only Unix-host regular-file ZIP entries via one libzip parser. Paths are ASCII relative allowlisted roots; explicit directories/links/special types, secrets by filename, root runtime state and caches, duplicate/case-colliding file paths and file/parent conflicts fail before destination creation. Required runtime files must exist. Encrypted entries and compression other than store/deflate fail. Limits: archive 64 MiB, per-file 16 MiB, total expanded 256 MiB, 12000 entries. Empty files and exactly per-file limit are valid.

Streams are copied in 64 KiB chunks into exclusive files with private permissions and fsync; actual length and CRC must match metadata. Never extractTo, chmod from archive permissions or execute archive code. On write/CRC failure a partial private scratch may remain; caller must discard it, never treat existence as success. The class never switches an active release. Caller's later transport must verify SHA256/source commit and bound time and storage; not implemented here.

Source and scratch are caller-controlled paths in this local checker. A later forced command must select fixed trusted paths itself and protect their parents/ownership; no parameter from SSH may become an arbitrary filesystem destination. No OS isolation against hostile same-UID PHP is claimed.

## APIs and environment

PHP APIs verified against official [external attributes](https://www.php.net/manual/en/ziparchive.getexternalattributesindex.php), [stream](https://www.php.net/manual/en/ziparchive.getstream.php) and [entry stats](https://www.php.net/manual/en/ziparchive.statindex.php) docs, and executed locally with the installed extension. Local C:/php/php.exe has php_zip.dll available but not enabled globally; tests explicitly load it with -d extension=zip, no php.ini change. Target zip extension was observed in hosting discovery 2026-09-25; exact ZipArchive API/runtime support must still be checked by future installer before activation.

## Evidence so far

- 32 ReleaseBundleTest cases / 134 assertions passed without warnings. Real ZIP/filesystem and subprocess tests; no mocks.
- Full suite before last four cases: 55 passed, 2 pre-existing Windows Unix-only skips, 207 assertions. Will rerun after review before commit; no assertion count fabricated for a later run.
- Pint passed for three new PHP files; diff-check previously passed, will rerun before handoff.
- No Linux CI run for this code yet; no claim of ready server deployment or complete S-01.

## Requested review

Read only this slice and its exact source. Check traversal/alias and archive metadata behavior, scratch failures, resource limits, whether Unix/DOS type interpretation is valid, maintained complexity, and tests. Identify blockers vs optional improvements. Do not edit, run commands, commit, push, use private keys/credentials, or inspect unrelated dirty planning changes. Return file/line evidence and do not claim tests were run by you.

## First review disposition and delta

Claude completed session e063130b-5a22-42b9-aff4-1be2f4a030f6 with no security blocker; raw report in S01_D3A_REVIEW_RAW.md.

- R1: ZIP selection and costs recorded in S01_D3_PLAN.md. Ustar was a reviewer proposal, never an approved decision; this is a technical implementer selection in existing scope, not a new owner business/security decision.
- R2 fixed: reject database SQLite/sidecars and db/dump, public/hot and public/storage trees; real archive test rows added.
- R3 fixed: accept only Unix-host regular entries; reject DOS-host link metadata, with test. Builder will set attributes explicitly even when executed locally on Windows.
- R4 fixed: BZIP2 rejection tested when fixture creation is supported. Local libzip supports it: no skip for this case.
- Optional 1-3 fixed: CLI warns to discard partial scratch, chmod before copying, streaming by the validated entry index. Secret filename exclusion expanded to id_dsa/id_ecdsa; it remains a heuristic, not a scanner.
- Claim narrowed: case-collisions of files are rejected; distinct case-colliding parent directory names remain allowed. No complete portable-directory alias guarantee is claimed.
- Target PHP 8.4.25 is verified by live D2 probe, not unknown as the review inferred; ZipArchive methods still await target installer check.
- Revised local slice: 38 cases / 159 assertions, all passed without warnings or skips. Final full-suite counts recorded in VERIFICATION after rerun. Linux CI still pending; no deploy active.

## Accepted delta review

Claude resumed e063130b-5a22-42b9-aff4-1be2f4a030f6 on 2026-09-29: completed, readOnlyViolation=false, R1-R4 and optional fixes accepted, no remaining blocker for this slice. Full final local suite: 65 passed, 2 Windows Unix-only skips, 252 assertions. Pint and diff-check passed. No claim of Linux CI or server deployment yet. Delta artifact: C:/Users/DELL/AppData/Local/Temp/caesar-s01-d3a-rereview-20260929/final.txt.

## Linux warning micro-fix

Snapshot 02b6eb0fbd750f38eb373dae2f0fe4505954f7b1 was pushed and draft PR #4 opened, dependent on draft PR #3; no merge. Push run 36503865609 and PR run 36503914885 passed. Linux log reported 62 passed, 5 warnings, 258 assertions: four existing FoundationTest warnings, one expected native libzip CRC warning in the corrupt-artifact regression. BZIP2 and AES cases actually ran and passed; no Unix skips.

Rather than suppress or disable the regression, readChunk now translates E_WARNING during exactly one fread into a fixed RuntimeException and restores the prior handler in finally. Claude read-only micro-review in the same session accepted it, with no edit detected; artifact C:/Users/DELL/AppData/Local/Temp/caesar-s01-d3a-warning-review-20260929/final.txt. Local slice still 38/159, full suite 65 passed /2 Windows skips/252 assertions; Pint and diff-check passed. Updated Linux run pending; if fclose emits a separate warning investigate it, do not conceal it.
