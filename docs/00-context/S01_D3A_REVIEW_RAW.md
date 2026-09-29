# Claude D3a review — read-only, 2026-09-29

Session e063130b-5a22-42b9-aff4-1be2f4a030f6. Original review before R2-R4 fixes; claims here are reviewer claims, not final verified state.

I've finished reading the slice and am writing up the review now. I only read files: I made no edits and ran no commands or tests. The test results below are Codex's, not mine.

# S-01-D3a review: `ReleaseBundle` private extraction

**Verdict:** I found no security blocker. Path traversal, aliasing, overwriting, following links, and zip bombs are all handled correctly. Three contract claims don't match the code, and one choice departs from the reviewed plan without a recorded decision. Fix or record these (R1–R4) before committing. The rest is optional or belongs to later slices.

**Files read in full:** `tools/deploy/ReleaseBundle.php`, `tools/deploy/check-bundle.php`, `tests/Feature/ReleaseBundleTest.php` and `.github/workflows/ci.yml`. I also looked at `S01_D3_PLAN_REVIEW.md` §2, `.gitignore` and `database/.gitignore`, and searched `DECISIONS.md` for "zip" and "ustar".

## What holds (checked against the source)

- **Paths:** Paths must match an ASCII regex. `.` and `..` segments are rejected, and so are trailing dots and Windows device names (`ReleaseBundle.php:84-110`). Backslash, `:` (NTFS alternate streams) and `~` (8.3 short names) can't appear because they're not in the allowed characters.
- **Validation before writing:** Everything is checked before the destination exists (`:20-23`). The tests confirm this by asserting the scratch folder is absent after a rejection (`Test:206-214`).
- **Duplicates:** Exact and case-only duplicates of the same file are rejected (`:54-56`). A file clashing with a folder of the same name is caught in both orders (`:137-145`).
- **Size limits:** Reading is capped at the declared size, then one extra byte is read to prove the entry ends there. Both libzip's CRC and our own CRC are checked (`:211-226`). A lying declared size can't expand past the limits.
- **No overwriting or link-following:** New files are created with `fopen('xb')`, which never overwrites and won't open through a symlink. Parent folders are checked with `is_link` (`:183`, `:203`). File modes, timestamps and link targets in the archive are ignored.
- **Unix type check:** `(attr>>16) & 0170000 === 0100000` is the correct regular-file test, and it only applies when the archive says the host is Unix. That's right.
- **Test count:** The file has 32 test cases, matching what Codex reported.

## Must fix or record before commit

**R1 (Medium, process): ZIP replaces the reviewed ustar design with no decision recorded.**
- `S01_D3_PLAN_REVIEW.md:91-96` recommended one uncompressed ustar reader, specifically so there would be no compression bomb and no dependence on the zip extension.
- This slice uses ZIP with deflate. There's no D-xxx decision for it, and "ZIP" doesn't appear in `S01_D3_PLAN.md`.
- The code bounds the risk correctly, but the change needs a decision entry (why ZIP, what it costs) so it isn't adopted silently.

**R2 (Medium, contract vs code): runtime state isn't fully rejected.**
- The contract says "root runtime state and caches" fail, but only `bootstrap/cache` is rejected (`:95-97`).
- These would still be accepted:
  - `database/*.sqlite*`: `database/database.sqlite` exists in this checkout. It's gitignored, but the extractor is the last line of defence.
  - `public/hot`: if present, Vite points assets at a dev server.
  - `public/storage/**`: if a builder dereferences the storage link, uploaded files end up in the release.
- **Fix:** reject these three patterns in `validatePath` and add three rows to `unsafePaths`.

**R3 (Medium): the DOS branch accepts files without any test, and may hide links.**
- `:119` accepts any DOS-host entry that lacks the 0x10 and 0x400 flags, and no test covers it.
- 7-Zip-style archives mark the host as DOS but still store a Unix mode, possibly a symlink, in the high 16 bits. The code accepts those. There's no exploit, because we always write a plain file. But the claim "explicit links fail" isn't true for DOS-host entries.
- **Simplest fix:** since the builder will be Linux CI, accept only Unix-host regular files and delete line 119.
- **Alternative:** if Windows-built bundles are needed, also reject any non-zero, non-regular high bits, and add accept and reject tests.

**R4 (Low–Medium): a claimed limit has no test.**
- "Compression other than store/deflate fails" (`:130`) isn't tested.
- **Fix:** add a case using `CM_BZIP2`, guarded by `ZipArchive::isCompressionMethodSupported`.

## Optional improvements (not blockers)

1. **CLI and partial scratch:** `check-bundle.php` is the caller here. On a failure after the scratch is created (`:14-16`), it prints only the error. It should also say the scratch is incomplete and must be discarded. I'm not recommending automatic recursive deletion.
2. **Permissions timing:** `chmod 0600` runs after the copy (`:189`), so a failed file keeps the default umask mode. It's still inside a 0700 folder. Applying the mode before the copy, or setting `umask(077)` for the call, would be cleaner.
3. **Read by index:** `getStream($entry['name'])` (`:170`) looks the entry up by name a second time. Storing the index and calling `getStreamIndex` (PHP ≥ 8.2) ties extraction exactly to what was validated. It's safe today because duplicates are rejected, and whether the server has PHP ≥ 8.2 isn't confirmed.
4. **Case collisions in folder names:** `App/x` next to `app/y` isn't rejected. Nothing gets overwritten, but the contract says "case-collisions fail". Either reject folder-name collisions too or narrow the wording to files.
5. **Secret filename list:** it's a heuristic, not a scanner (`:107`). It's missing `id_ecdsa` and `id_dsa`. Rejecting `*.pem` isn't possible because `composer/ca-bundle` ships `cacert.pem`. Say this explicitly in the docs.
6. **Exit code:** 78 (`EX_CONFIG`) is used for bad bundles. 65 (`EX_DATAERR`) is more accurate. Cosmetic.
7. **Test boundaries:** exactly 12000 entries and exactly 256 MiB aren't tested. The corrupt-content test (`:175-186`) doesn't check which error fired or what state the scratch is in.

## Requirements for later slices (record in the handoff)

- **Hash before opening:** SHA256 and the source commit must be verified **before** `extract()`. libzip reads the whole central directory at `open()`, before our entry limit applies. A 64 MiB archive can hold about 1.4M entries' worth of directory data, allocated as C memory outside PHP's `memory_limit`.
- **Permissions at activation:** folders are 0700 and files 0600 after extraction. If the web handler or static file serving doesn't run as the account user (still unverified, `PLAN_REVIEW:32,165`), `public/` will return 403. The activation step must set explicit modes itself, never taken from the archive.
- **Crash safety:** only files are fsynced, not folders. After a crash, a scratch can look complete but be missing files. Completion must be proven by a marker written last (after syncing folders) or by re-verifying, never by the folder existing.
- **Bundle roots:** the allowed roots don't include `lang/`. An Arabic CRM that publishes language files would be rejected. Add it when it's needed.
- **Builder attributes:** the builder must set Unix attributes explicitly (`0100644<<16`). The tests set them by hand for every entry (`Test:195`), which suggests libzip's defaults would be rejected.

## Not verified

- I ran no tests, Pint or diff-check.
- Linux CI hasn't run this code yet. The AES-256 test (`Test:154`) will fail if CI's libzip lacks encryption support.
- ZipArchive support on the target server is unconfirmed.
- The Windows `-d extension=zip` subprocess behaviour when zip is already enabled globally is untested.

## Next steps

- **Codex:** fix R2–R4, or argue them with evidence. Then rerun the full suite and Pint and report the actual counts.
- **You (project owner):** approve ZIP over ustar as a recorded decision (R1), or send it back to ustar.
- **Re-review:** only R1–R3 need a targeted re-review.
